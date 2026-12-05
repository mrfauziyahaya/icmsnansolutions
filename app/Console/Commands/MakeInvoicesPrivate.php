<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Services\InvoiceService;
use Illuminate\Console\Command;

/**
 * One-off after deploying private invoices: move every invoice PDF still on
 * the public disk (reachable at /storage/invoices/INV-YYYY-NNNN.pdf) to the
 * private disk. Safe to run again; it skips what has already moved.
 */
class MakeInvoicesPrivate extends Command
{
    protected $signature = 'invoices:make-private';

    protected $description = 'Move invoice PDFs from the public disk to the private disk';

    public function handle(InvoiceService $invoices): int
    {
        $moved = 0;

        Invoice::whereNotNull('pdf_path')->orderBy('id')->each(function (Invoice $invoice) use ($invoices, &$moved) {
            if ($invoices->makePrivate($invoice)) {
                $moved++;
            }
        });

        $this->info("Moved {$moved} invoice PDF(s) to the private disk.");

        return self::SUCCESS;
    }
}
