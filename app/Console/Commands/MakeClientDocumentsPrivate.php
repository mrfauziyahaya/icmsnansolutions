<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\ClientDocuments;
use Illuminate\Console\Command;

/**
 * One-off after deploying private client documents: move every document still
 * on the public disk (reachable at /storage/documents/...) to the private
 * disk. Safe to run again.
 */
class MakeClientDocumentsPrivate extends Command
{
    protected $signature = 'clients:make-documents-private';

    protected $description = 'Move client policy documents from the public disk to the private disk';

    public function handle(ClientDocuments $documents): int
    {
        $moved = 0;

        Client::whereNotNull('document_path')->orderBy('client_id')->each(function (Client $client) use ($documents, &$moved) {
            if ($documents->makePrivate($client)) {
                $moved++;
            }
        });

        $this->info("Moved {$moved} client document(s) to the private disk.");

        return self::SUCCESS;
    }
}
