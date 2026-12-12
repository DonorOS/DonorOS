<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\GiftBatch;
use App\Services\Gifts\DepositSummaryService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptRenderService;
use Illuminate\Http\Response;

/**
 * Serves the deposit summary of a batch as a PDF to send with the deposit.
 */
final class DepositSummaryController extends Controller
{
    public function __invoke(
        GiftBatch $batch,
        DepositSummaryService $deposits,
        OrganizationSettingsService $settings,
        MoneyService $money,
        ReceiptRenderService $renderer,
    ): Response {
        $html = view('batches.deposit-summary', [
            'deposit' => $deposits->for($batch),
            'organization' => $settings->current(),
            'money' => $money,
        ])->render();

        return response($renderer->pdf($html), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="deposit-summary-batch-'.$batch->id.'.pdf"',
        ]);
    }
}
