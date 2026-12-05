<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\Storage;

class InvoiceController extends Controller
{
    public function download(Invoice $invoice, InvoiceService $invoices)
    {
        // An invoice from before the move to the private disk: move it now.
        $invoices->makePrivate($invoice);

        if (! $invoice->pdf_path || ! Storage::disk(InvoiceService::DISK)->exists($invoice->pdf_path)) {
            abort(404, 'Invoice PDF not found.');
        }

        return Storage::disk(InvoiceService::DISK)->download(
            $invoice->pdf_path,
            $invoice->invoice_number . '.pdf'
        );
    }
}
