<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DeliveryMethod;
use App\Models\ReceiptRun;
use App\Services\Receipts\ReceiptRenderService;
use Illuminate\Http\Response;

/**
 * Serves the receipts of a run that go out by mail as one PDF to print,
 * each starting on a new page.
 */
final class ReceiptRunPacketController extends Controller
{
    public function __invoke(ReceiptRun $run, ReceiptRenderService $renderer): Response
    {
        $documents = $run->receipts()
            ->whereNull('voided_at')
            ->where('delivery_method', DeliveryMethod::PdfPrint)
            ->orderBy('receipt_number')
            ->pluck('body_html');

        abort_if($documents->isEmpty(), 404);

        return response($renderer->packet($documents), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="receipts-to-print-'.$run->id.'.pdf"',
        ]);
    }
}
