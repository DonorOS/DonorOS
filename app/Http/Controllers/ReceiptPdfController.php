<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Receipt;
use App\Services\Receipts\ReceiptRenderService;
use Illuminate\Http\Response;

/**
 * Serves an issued receipt as a PDF, made from the document stored with it.
 */
final class ReceiptPdfController extends Controller
{
    public function __invoke(Receipt $receipt, ReceiptRenderService $renderer): Response
    {
        return response($renderer->pdf($receipt->body_html), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$receipt->pdfFilename().'"',
        ]);
    }
}
