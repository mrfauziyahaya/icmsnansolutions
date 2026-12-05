<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\Payments\FormPostGateway;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\TurnstileService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(
        private PaymentGatewayManager $gateways,
        private TurnstileService $turnstile,
    ) {}

    // ── Public checkout ──────────────────────────────────────────────────────

    public function create(Request $request)
    {
        // Opening /pay?preview=<token> unlocks this browser, then drops the token
        // from the URL so it can't leak through history or the Referer header.
        $token = (string) config('services.payments.preview_token');
        if ($token !== '' && hash_equals($token, (string) $request->query('preview', ''))) {
            $request->session()->put('pay_preview', hash('sha256', $token));

            return redirect()->route('pay.create');
        }

        return view('pay.create', [
            'options'   => $this->gateways->checkoutOptions(null, null, $this->previewGateways($request)),
            'minAmount' => (float) config('services.payments.min_amount'),
            'maxAmount' => (float) config('services.payments.max_amount'),
            'bnplMin'   => (float) config('services.payments.bnpl_min'),
        ]);
    }

    /**
     * Hidden gateways this browser may use, for testing one before customers
     * see it. Compared against the current token, so changing or removing
     * PAYMENT_PREVIEW_TOKEN revokes every unlocked browser.
     *
     * @return array<int, string>
     */
    private function previewGateways(Request $request): array
    {
        $token = (string) config('services.payments.preview_token');

        if ($token === '' || ! hash_equals(hash('sha256', $token), (string) $request->session()->get('pay_preview', ''))) {
            return [];
        }

        return (array) config('services.payments.preview_gateways', []);
    }

    /**
     * The site a webhook belongs to. Callbacks arrive on the domain we handed
     * the gateway, so the host is authoritative; unknown hosts fall back to the
     * default site rather than guessing.
     */
    private function siteForRequest(Request $request): string
    {
        return app(\App\Services\SiteManager::class)->keyForHost($request->getHost())
            ?? app(\App\Services\SiteManager::class)->defaultKey();
    }

    public function store(Request $request)
    {
        $min = (float) config('services.payments.min_amount');
        $max = (float) config('services.payments.max_amount');

        $validated = $request->validate([
            'payer_name'  => 'required|string|max:255',
            'payer_email' => 'required|email|max:255',
            'payer_phone' => 'required|string|max:20',
            'address'     => 'required|string|max:500',
            'postcode'    => 'required|string|max:12',
            'amount'      => "required|numeric|min:{$min}|max:{$max}",
            'gateway'     => 'required|string',
        ]);

        if (! $this->turnstile->verify($request->input('cf-turnstile-response'), $request->ip())) {
            return back()->withInput()->withErrors([
                'captcha' => 'Pengesahan keselamatan gagal. Sila cuba lagi.',
            ]);
        }

        // Resolve the submitted option against what's actually available for this
        // amount; the client could have posted a hidden, unconfigured, or
        // BNPL-below-minimum option. A CHIP option also carries its method.
        $option = $this->gateways->resolveOption($validated['gateway'], (float) $validated['amount'], null, $this->previewGateways($request));
        if (! $option) {
            return back()->withInput()->withErrors([
                'gateway' => 'Kaedah pembayaran ini tidak tersedia untuk jumlah tersebut.',
            ]);
        }

        $site = site()->key();

        // Recorded as pending first, so an abandoned or failed attempt is still on record.
        $payment = Payment::create([
            'reference'   => Payment::nextReference($site),
            'site'        => $site,
            'payer_name'  => strtoupper($validated['payer_name']),
            'payer_email' => $validated['payer_email'],
            'payer_phone' => $validated['payer_phone'],
            'address'     => $validated['address'],
            'postcode'    => $validated['postcode'],
            'amount'      => $validated['amount'],
            'currency'    => 'MYR',
            'gateway'     => $option['gateway'],
            'method'      => $option['method'],
            'status'      => 'pending',
            'ip_address'  => $request->ip(),
        ]);

        try {
            $checkoutUrl = $this->gateways->driver($payment->gateway, $site)->createPayment($payment);
        } catch (GatewayException $e) {
            $payment->update(['status' => 'failed', 'failure_reason' => $e->getMessage()]);
            Log::error("Payment {$payment->reference} could not start: {$e->getMessage()}");

            return back()->withInput()->withErrors([
                'gateway' => 'Kaedah pembayaran ini tidak dapat digunakan buat masa ini. Sila pilih yang lain.',
            ]);
        }

        return redirect()->away($checkoutUrl);
    }

    /**
     * Entry point for gateways that must be entered by form POST (RHB Pay).
     * The link is signed in createPayment(); the form — and its short-lived
     * token — is built fresh here so a slow page load can't expire it.
     */
    public function handoff(string $reference)
    {
        $payment = Payment::where('reference', $reference)->firstOrFail();

        if (! $payment->isPending()) {
            return redirect()->route(
                $payment->isPaid() ? 'pay.success' : 'pay.failed',
                ['reference' => $payment->reference]
            );
        }

        $driver = $this->gateways->driver($payment->gateway, $payment->site);
        abort_unless($driver instanceof FormPostGateway, 404);

        try {
            $form = $driver->checkoutForm($payment);
        } catch (GatewayException $e) {
            $payment->update(['status' => 'failed', 'failure_reason' => $e->getMessage()]);
            Log::error("Payment {$payment->reference} could not start: {$e->getMessage()}");

            return redirect()->route('pay.create')->withErrors([
                'gateway' => 'Kaedah pembayaran ini tidak dapat digunakan buat masa ini. Sila pilih yang lain.',
            ]);
        }

        return view('pay.handoff', $form);
    }

    public function success(Request $request)
    {
        $payment = $this->findByReference($request->query('reference'));

        // Don't trust the redirect — confirm with the gateway. A webhook may not
        // have arrived yet, and /pay/success could be opened directly.
        $payment?->reconcile();

        return view('pay.result', [
            'payment' => $payment,
            'ok'      => $payment?->isPaid() ?? true,
        ]);
    }

    public function failed(Request $request)
    {
        $payment = $this->findByReference($request->query('reference'));
        $payment?->reconcile();

        return view('pay.result', [
            'payment' => $payment,
            'ok'      => $payment?->isPaid() ?? false,
        ]);
    }

    // ── Webhook ──────────────────────────────────────────────────────────────

    public function webhook(Request $request, string $gateway)
    {
        if (! $this->gateways->exists($gateway)) {
            return response()->json(['error' => 'unknown gateway'], 404);
        }

        // Verify with the credentials of the site this callback arrived on.
        $site   = $this->siteForRequest($request);
        $driver = $this->gateways->driver($gateway, $site);

        // A gateway without its credentials on this site cannot verify anything:
        // a blank secret would let anyone sign a "paid" callback. Refuse.
        if (! $driver->isConfigured()) {
            Log::warning("Webhook [{$gateway}] refused: not configured on site '{$site}'.");
            return response()->json(['error' => 'not configured'], 400);
        }

        try {
            $result = $driver->verifyCallback($request);
        } catch (GatewayException $e) {
            Log::error("Webhook [{$gateway}] rejected: {$e->getMessage()}");

            // A payer is waiting on a browser return — send them to the result
            // page, which confirms with the gateway rather than trusting this.
            if ($this->isBrowserReturn($gateway, $request)) {
                return redirect()->route('pay.failed', ['reference' => $request->input('rp_orderId')]);
            }

            return response()->json(['error' => 'invalid'], 400);
        }

        $payment = Payment::where('reference', $result['reference'] ?? '')->first();

        if (! $payment) {
            Log::warning("Webhook [{$gateway}] for unknown reference: " . ($result['reference'] ?? 'null'));
            return response()->json(['error' => 'not found'], 404);
        }

        // Fail closed: a callback delivered to one domain must never settle a
        // payment belonging to another site.
        if ($payment->site !== $site) {
            Log::warning("Webhook [{$gateway}] site mismatch for {$payment->reference}: arrived on '{$site}', payment belongs to '{$payment->site}'.");
            return response()->json(['error' => 'site mismatch'], 409);
        }

        // Only the gateway the payment was created on may settle it.
        if ($payment->gateway !== $gateway) {
            Log::warning("Webhook [{$gateway}] gateway mismatch for {$payment->reference}: payment uses '{$payment->gateway}'.");
            return response()->json(['error' => 'gateway mismatch'], 409);
        }

        // Idempotent: gateways retry, and a settled payment must not be reopened.
        // Still ACK so the gateway stops retrying.
        if ($payment->status !== 'paid') {
            $payment->update([
                'status'            => $result['status'],
                'gateway_reference' => $result['gateway_reference'] ?? $payment->gateway_reference,
                'paid_at'           => $result['status'] === 'paid' ? now() : null,
                'failure_reason'    => $result['reason'] ?? null,
                'callback_payload'  => $request->all(),
            ]);
        }

        return $this->webhookAck($gateway, $request, $payment->fresh());
    }

    /**
     * Build the response a gateway expects from its webhook. Most accept any 200;
     * Fiuu is special — its callback wants the literal "CBTOKEN:MPSTATOK", and its
     * browser "return" POST should redirect the payer to the result page.
     */
    private function webhookAck(string $gateway, Request $request, Payment $payment)
    {
        if ($gateway === 'fiuu') {
            $nbcb = (string) $request->input('nbcb', '');

            // No nbcb = browser return URL → send the payer to the result page.
            if ($nbcb === '') {
                return redirect()->route(
                    $payment->isPaid() ? 'pay.success' : 'pay.failed',
                    ['reference' => $payment->reference]
                );
            }

            // nbcb=1 = callback URL, must echo this exact token to ACK.
            if ($nbcb === '1') {
                return response('CBTOKEN:MPSTATOK');
            }

            // nbcb=2 = notification URL.
            return response('OK');
        }

        if ($this->isBrowserReturn($gateway, $request)) {
            return redirect()->route(
                $payment->isPaid() ? 'pay.success' : 'pay.failed',
                ['reference' => $payment->reference]
            );
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * RHB Pay sends its browser return (Indirect Message) to the webhook as a
     * form POST; its server-to-server Direct Message is JSON.
     */
    private function isBrowserReturn(string $gateway, Request $request): bool
    {
        return $gateway === 'rhb' && ! $request->isJson();
    }

    // ── Admin ────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status', '');

        // Admin lives on NAN Solutions but lists payments from every site;
        // ?site=reniu narrows it to one.
        $siteFilter = $request->input('site', '');
        $siteFilter = app(\App\Services\SiteManager::class)->exists($siteFilter) ? $siteFilter : '';

        $payments = Payment::query()
            ->forSite($siteFilter ?: null)
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('reference', 'like', "%{$search}%")
                      ->orWhere('payer_name', 'like', "%{$search}%")
                      ->orWhere('payer_phone', 'like', "%{$search}%")
                      ->orWhere('payer_email', 'like', "%{$search}%");
                });
            })
            ->when($status !== '', fn($q) => $q->where('status', $status))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        // Totals respect the site filter so the cards match the list below.
        $scoped = fn () => Payment::query()->forSite($siteFilter ?: null);

        $totals = [
            'paid'    => $scoped()->where('status', 'paid')->sum('amount'),
            'count'   => $scoped()->count(),
            'pending' => $scoped()->where('status', 'pending')->count(),
            'failed'  => $scoped()->where('status', 'failed')->count(),
        ];

        return view('payments.index', compact('payments', 'search', 'status', 'totals', 'siteFilter'));
    }

    public function show(Payment $payment)
    {
        return view('payments.show', compact('payment'));
    }

    private function findByReference(?string $reference): ?Payment
    {
        return $reference ? Payment::where('reference', $reference)->first() : null;
    }
}
