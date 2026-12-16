<?php

declare(strict_types=1);

use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Actions\Organization\UpdateReceiptSettingsAction;
use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\VoidReceiptAction;
use App\Enums\DeliveryMethod;
use App\Models\Constituent;
use App\Models\GiftBatch;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Models\User;
use App\Services\Gifts\DepositSummaryService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptDocumentService;

/**
 * Issue a receipt for a new gift, as part of a run when one is given.
 */
function issuedReceipt(DeliveryMethod $deliveryMethod = DeliveryMethod::PdfPrint, ?ReceiptRun $run = null): Receipt
{
    return app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), 12_500)),
        $deliveryMethod,
        run: $run,
    );
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
});

it('asks a visitor to sign in before serving a document', function (Closure $path) {
    User::factory()->create();

    $this->get($path())->assertRedirect('/login');
})->with([
    'a receipt' => [fn () => '/receipts/'.issuedReceipt()->id.'/pdf'],
    'a run\'s printable packet' => [fn () => '/receipt-runs/'.ReceiptRun::factory()->create()->id.'/packet'],
    'a deposit summary' => [fn () => '/gift-batches/'.GiftBatch::factory()->create()->id.'/deposit-summary'],
]);

it('serves an issued receipt as a PDF', function () {
    $receipt = issuedReceipt();

    $response = $this->actingAs(User::factory()->create())->get(route('filament.app.receipts.pdf', $receipt));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="receipt-000001.pdf"');
    expect($response->getContent())->toStartWith('%PDF-');
});

it('serves a receipt with the tax status it was issued with, after the wording has changed', function () {
    $staff = User::factory()->create();
    $earlier = issuedReceipt();

    app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(
        legalName: 'Riverbend Community Fund, Inc.',
        ein: '12-3456789',
        taxStatus: '{legal_name} is a registered charity in England and Wales, number 1187654.',
    ));

    $later = issuedReceipt();
    $download = fn (Receipt $receipt): string => pdfText(
        (string) $this->actingAs($staff)->get(route('filament.app.receipts.pdf', $receipt))->assertOk()->getContent(),
    );

    expect($earlier->refresh()->snapshot['statements']['tax_status'])
        ->toBe('Riverbend Community Fund, Inc. is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN 12-3456789.')
        ->and($download($earlier))
        ->toContain('Riverbend Community Fund, Inc. is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN 12-3456789.')
        ->not->toContain('registered charity')
        ->and($later->snapshot['statements']['tax_status'])
        ->toBe('Riverbend Community Fund, Inc. is a registered charity in England and Wales, number 1187654.')
        ->and($download($later))
        ->toContain('Riverbend Community Fund, Inc. is a registered charity in England and Wales, number 1187654.')
        ->not->toContain('501(c)(3)');
});

it('reads the words of a PDF whose compressed text ends in a carriage return', function () {
    // About one stream in 256 ends in that byte, which is the stream's own and not a line ending.
    $line = collect(range(1, 5_000))
        ->map(fn (int $number): string => "Receipt line {$number}")
        ->first(fn (string $line): bool => str_ends_with((string) gzcompress("[({$line})] TJ"), "\r"));

    expect($line)->not->toBeNull()
        ->and(pdfText("<< /Filter /FlateDecode >>\nstream\n".gzcompress("[({$line})] TJ")."\nendstream\nendobj"))->toBe($line);
});

it('still serves a voided receipt, which stays on record', function () {
    $receipt = issuedReceipt();
    app(VoidReceiptAction::class)->handle($receipt, 'Issued in error');

    $this->actingAs(User::factory()->create())->get(route('filament.app.receipts.pdf', $receipt))->assertOk();
});

it('serves the receipts a run left to print as one PDF, a page each', function () {
    $run = ReceiptRun::factory()->create();
    issuedReceipt(DeliveryMethod::PdfPrint, $run);
    issuedReceipt(DeliveryMethod::PdfPrint, $run);
    issuedReceipt(DeliveryMethod::Email, $run);
    app(VoidReceiptAction::class)->handle(issuedReceipt(DeliveryMethod::PdfPrint, $run), 'Issued in error');
    issuedReceipt(DeliveryMethod::PdfPrint);

    $response = $this->actingAs(User::factory()->create())->get(route('filament.app.receipt-runs.packet', $run));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="receipts-to-print-'.$run->id.'.pdf"');
    expect((int) preg_match_all('~/Type\s*/Page(?!s)~', (string) $response->getContent()))->toBe(2);
});

it('has no packet for a run with nothing to print', function () {
    $run = ReceiptRun::factory()->create();
    issuedReceipt(DeliveryMethod::Email, $run);

    $this->actingAs(User::factory()->create())->get(route('filament.app.receipt-runs.packet', $run))->assertNotFound();
});

it('serves the deposit summary of a batch as a PDF', function () {
    $batch = GiftBatch::factory()->create(['name' => 'Monday mail']);
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch, checkNumber: '1042');

    $response = $this->actingAs(User::factory()->create())->get(route('filament.app.gift-batches.deposit-summary', $batch));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="deposit-summary-batch-'.$batch->id.'.pdf"');
    expect($response->getContent())->toStartWith('%PDF-');
});

it('lays the deposit summary out with each check, the total, and the funds', function () {
    $batch = GiftBatch::factory()->create(['name' => 'Monday mail', 'deposit_date' => '2026-12-14']);
    recordGift(Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), 10_000, batch: $batch, checkNumber: '1042');

    $this->view('batches.deposit-summary', [
        'deposit' => app(DepositSummaryService::class)->for($batch),
        'organization' => app(OrganizationSettingsService::class)->current(),
        'money' => app(MoneyService::class),
    ])->assertSeeInOrder(['Riverbend Community Fund', 'Deposit summary', 'Monday mail', 'December 14, 2026', '1042', 'Ada Lovelace', 'Check', '$100.00', 'Total of 1 item', '$100.00']);
});
