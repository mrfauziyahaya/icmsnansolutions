<?php

namespace Tests\Feature;

use App\Services\TurnstileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The public forms send e-mail, WhatsApp and create gateway orders, so they
 * are rate-limited per address, and in production a missing captcha key
 * refuses the form instead of silently switching the captcha off.
 */
class PublicFormAbuseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
    }

    private function withoutTurnstileKeys(): void
    {
        config()->set('sites.sites.nansolutions.turnstile', ['site_key' => null, 'secret_key' => null]);
        config()->set('sites.sites.reniu.turnstile', ['site_key' => null, 'secret_key' => null]);
        config()->set('services.turnstile', ['site_key' => null, 'secret_key' => null]);
    }

    public function test_in_production_a_missing_captcha_key_refuses_the_request(): void
    {
        $this->withoutTurnstileKeys();
        $this->app['env'] = 'production';

        $this->assertFalse(app(TurnstileService::class)->verify('any-token', '1.2.3.4'));
    }

    public function test_outside_production_a_missing_captcha_key_is_skipped(): void
    {
        $this->withoutTurnstileKeys();

        $this->assertTrue(app(TurnstileService::class)->verify(null, '1.2.3.4'));
    }

    public function test_with_keys_set_a_blank_token_is_refused_without_calling_cloudflare(): void
    {
        config()->set('sites.sites.nansolutions.turnstile', ['site_key' => 'site', 'secret_key' => 'secret']);

        $this->assertFalse(app(TurnstileService::class)->verify('', '1.2.3.4', 'nansolutions'));
        Http::assertNothingSent();
    }

    /** @return array<string, array{string, int}> */
    public static function limitedRoutes(): array
    {
        return [
            'pay'           => ['/pay', 10],
            'quote request' => ['/quote-request', 5],
            'contact'       => ['/hubungi', 5],
        ];
    }

    /** @dataProvider limitedRoutes */
    public function test_public_posts_are_rate_limited(string $uri, int $limit): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);

        for ($i = 0; $i < $limit; $i++) {
            $this->post('http://icms.nansolutions.com.my' . $uri, [])->assertStatus(302);
        }

        $this->post('http://icms.nansolutions.com.my' . $uri, [])->assertStatus(429);
    }

    public function test_the_webhook_is_rate_limited_generously(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->post('http://icms.nansolutions.com.my/webhooks/payments/nope', [])->assertStatus(404);
        }

        $this->post('http://icms.nansolutions.com.my/webhooks/payments/nope', [])->assertStatus(429);
    }
}
