<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Services\ClientDocuments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class LookupController extends Controller
{
    /**
     * Public policy lookup. Both the IC / company no. and the plate must match:
     * an IC number alone is too easy to come by to unlock a client's name,
     * address, phone and policy. The route is rate-limited in routes/web.php.
     */
    public function index(Request $request)
    {
        $ic    = strtoupper(trim((string) $request->query('ic', '')));
        $plate = strtoupper(preg_replace('/\s+/', '', (string) $request->query('plate', '')));

        if ($ic === '' && $plate === '') {
            return view('lookup.index', ['ic' => '', 'plate' => '']);
        }

        if ($ic === '' || $plate === '') {
            return view('lookup.index', [
                'ic'    => $ic,
                'plate' => $plate,
                'error' => 'Please enter both your IC / Company No. and your vehicle plate number.',
            ]);
        }

        $client = Client::where('mykad_companyno', $ic)
            ->whereRaw("REPLACE(UPPER(plate), ' ', '') = ?", [$plate])
            ->first();

        if ($client) {
            // The cover note is on the private disk: hand out a link that works
            // for half an hour and only for this client.
            $documentUrl = $client->document_path
                ? URL::temporarySignedRoute('lookup.document', now()->addMinutes(30), $client)
                : null;

            return view('lookup.show', compact('client', 'documentUrl'));
        }

        return view('lookup.index', [
            'ic'    => $ic,
            'plate' => $plate,
            'error' => 'No policy found matching those details.',
        ]);
    }

    /** The customer's document, through the signed link from the lookup page. */
    public function document(Client $client, ClientDocuments $documents)
    {
        return $documents->respond($client);
    }
}
