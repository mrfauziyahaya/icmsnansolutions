<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The public webhook must never settle a payment it cannot prove is paid:
 * a gateway with no secret on that site refuses every callback, a callback
 * from one gateway cannot settle another gateway's payment, and a paid
 * payment stays paid. Fiuu is used as the vehicle because its skey is an
 * md5 that anyone can compute once the secret is known (or blank).
 */
class PaymentWebhookHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const MERCHANT = 'nan_merchant';
    private const SECRET   = 'fiuu-secret';

    protected function setUp(): void
    {
        parent::setUp();

        // Never reach a real gateway or Meta from here.
        Http::fake();

        config()->set('sites.sites.nansolutions.gateways.fiuu.config', [
            'merchant_id'         => self::MERCHANT,
            'verify_key'          => 'verify',
            'secret_key'          => self::SECRET,
            'sandbox'             => false,
            'vcode_with_currency' => false,
        ]);
    }

    private function payment(array $attrs = []): Payment
    {
        return Payment::create(array_merge([
            'reference'   => 'PAY-2026-0001',
            'site'        => 'nansolutions',
            'payer_name'  => 'AHMAD BIN ALI',
            'payer_email' => 'ahmad@example.com',
            'payer_phone' => '0123456789',
            'address'     => 'No 1, Jalan Test',
            'amount'      => 100.00,
            'currency'    => 'MYR',
            'gateway'     => 'fiuu',
            'status'      => 'pending',
        ], $attrs));
    }

    /** A Fiuu server callback (nbcb=1) signed with $secret, as Fiuu signs it. */
    private function fiuuCallback(string $orderid, string $status = '00', string $secret = self::SECRET): array
    {
        $f = [
            'tranID'   => 'T123',
            'orderid'  => $orderid,
            'status'   => $status,
            'domain'   => self::MERCHANT,
            'amount'   => '100.00',
            'currency' => 'MYR',
            'appcode'  => 'A1',
            'paydate'  => '2026-12-05 10:00:00',
            'nbcb'     => '1',
        ];
        $key0     = md5($f['tranID'] . $f['orderid'] . $f['status'] . $f['domain'] . $f['amount'] . $f['currency']);
        $f['skey'] = md5($f['paydate'] . $f['domain'] . $key0 . $f['appcode'] . $secret);

        return $f;
    }

    private function sendWebhook(array $fields, string $gateway = 'fiuu')
    {
        return $this->post("http://icms.nansolutions.com.my/webhooks/payments/{$gateway}", $fields);
    }

    public function test_a_correctly_signed_fiuu_callback_marks_the_payment_paid(): void
    {
        $payment = $this->payment();

        $this->sendWebhook($this->fiuuCallback($payment->reference))
            ->assertOk()
            ->assertSee('CBTOKEN:MPSTATOK');

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_a_fiuu_callback_with_a_wrong_skey_is_refused(): void
    {
        $payment = $this->payment();

        $this->sendWebhook($this->fiuuCallback($payment->reference, '00', 'guessed-secret'))
            ->assertStatus(400);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_gateway_with_a_blank_secret_refuses_a_callback_signed_with_the_blank_secret(): void
    {
        config()->set('sites.sites.nansolutions.gateways.fiuu.config.secret_key', '');
        $payment = $this->payment();

        $this->sendWebhook($this->fiuuCallback($payment->reference, '00', ''))
            ->assertStatus(400);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_callback_from_one_gateway_cannot_settle_another_gateways_payment(): void
    {
        $payment = $this->payment(['gateway' => 'chip']);

        $this->sendWebhook($this->fiuuCallback($payment->reference))
            ->assertStatus(409);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_paid_payment_stays_paid_when_a_failure_callback_follows(): void
    {
        $payment = $this->payment();

        $this->sendWebhook($this->fiuuCallback($payment->reference, '00'))->assertOk();
        $this->sendWebhook($this->fiuuCallback($payment->reference, '11'))->assertOk();

        $fresh = $payment->fresh();
        $this->assertSame('paid', $fresh->status);
        $this->assertNotNull($fresh->paid_at);
    }
}
