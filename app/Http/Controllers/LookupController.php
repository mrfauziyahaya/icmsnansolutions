<?php

namespace App\Http\Controllers;

use App\Models\Client;
use Illuminate\Http\Request;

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
            return view('lookup.show', compact('client'));
        }

        return view('lookup.index', [
            'ic'    => $ic,
            'plate' => $plate,
            'error' => 'No policy found matching those details.',
        ]);
    }
}
