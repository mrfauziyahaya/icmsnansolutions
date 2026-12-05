<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * CHIP signs each callback body with its private key (RSA-SHA256, base64 in
 * X-Signature); we verify with the public key from the CHIP dashboard. A key
 * pair is generated here, so CHIP itself is never called.
 */
class ChipCallbackSignatureTest extends TestCase
{
    use RefreshDatabase;

    private \OpenSSLAsymmetricKey $privateKey;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();

        $this->privateKey = self::newKey();
        $publicKey        = openssl_pkey_get_details($this->privateKey)['key'];

        config()->set('sites.sites.nansolutions.gateways.chip.config', [
            'api_key'            => 'test-key',
            'brand_id'           => 'brand',
            'base_url'           => 'https://gate.chip-in.asia/api/v1',
            'webhook_public_key' => $publicKey,
        ]);
    }

    /** A fresh RSA key. Windows PHP needs its bundled openssl.cnf to make one. */
    private static function newKey(): \OpenSSLAsymmetricKey
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key     = openssl_pkey_new($options);

        if ($key === false) {
            $key = openssl_pkey_new($options + ['config' => dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf']);
        }

        if ($key === false) {
            self::markTestSkipped('OpenSSL cannot generate an RSA key here.');
        }

        return $key;
    }

    private function payment(): Payment
    {
        return Payment::create([
            'reference'         => 'PAY-2026-0001',
            'site'              => 'nansolutions',
            'payer_name'        => 'AHMAD BIN ALI',
            'payer_email'       => 'ahmad@example.com',
            'payer_phone'       => '0123456789',
            'address'           => 'No 1, Jalan Test',
            'amount'            => 100.00,
            'currency'          => 'MYR',
            'gateway'           => 'chip',
            'gateway_reference' => 'purchase-1',
            'status'            => 'pending',
        ]);
    }

    private function body(string $status = 'paid'): string
    {
        return json_encode(['id' => 'purchase-1', 'reference' => 'PAY-2026-0001', 'status' => $status]);
    }

    private function sign(string $body, ?\OpenSSLAsymmetricKey $key = null): string
    {
        openssl_sign($body, $signature, $key ?? $this->privateKey, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    private function deliver(string $body, ?string $signature)
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($signature !== null) {
            $headers['HTTP_X_SIGNATURE'] = $signature;
        }

        return $this->call('POST', 'http://icms.nansolutions.com.my/webhooks/payments/chip', [], [], [], $headers, $body);
    }

    public function test_a_correctly_signed_paid_callback_settles_the_payment(): void
    {
        $payment = $this->payment();
        $body    = $this->body();

        $this->deliver($body, $this->sign($body))->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_a_callback_without_a_signature_is_refused(): void
    {
        $payment = $this->payment();

        $this->deliver($this->body(), null)->assertStatus(400);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_callback_signed_by_another_key_is_refused(): void
    {
        $payment = $this->payment();
        $body    = $this->body();
        $other   = self::newKey();

        $this->deliver($body, $this->sign($body, $other))->assertStatus(400);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_body_altered_after_signing_is_refused(): void
    {
        $payment   = $this->payment();
        $signature = $this->sign($this->body('created'));

        $this->deliver($this->body('paid'), $signature)->assertStatus(400);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_without_a_public_key_every_callback_is_refused(): void
    {
        config()->set('sites.sites.nansolutions.gateways.chip.config.webhook_public_key', null);
        $payment = $this->payment();
        $body    = $this->body();

        $this->deliver($body, $this->sign($body))->assertStatus(400);

        $this->assertSame('pending', $payment->fresh()->status);
    }
}
