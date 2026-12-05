<?php

namespace Tests\Feature;

use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public policy lookup must not hand a client's record to someone who
 * knows only an IC number. Both the IC and the plate must match, the agency's
 * cost price (nett premium) is never shown, and the route is rate-limited.
 */
class LookupPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function client(array $attrs = []): Client
    {
        return Client::create(array_merge([
            'name'              => 'AHMAD BIN ALI',
            'phone'             => '0123456789',
            'category'          => 'motor',
            'plate'             => 'WKL5521',
            'insurance_company' => 'Zurich',
            'nettpremium'       => 876.54,
            'premium'           => 1000,
            'mykad_companyno'   => '900101015555',
            'address1'          => 'No 1 Jalan Rahsia',
            'inception_date'    => '2026-01-01',
            'expiry_date'       => '2026-12-31',
        ], $attrs));
    }

    public function test_an_ic_alone_shows_nothing_about_the_client(): void
    {
        $this->client();

        $this->get('/lookup?ic=900101015555')
            ->assertOk()
            ->assertDontSee('AHMAD BIN ALI')
            ->assertDontSee('Jalan Rahsia')
            ->assertDontSee('WKL5521');
    }

    public function test_an_ic_alone_does_not_list_the_clients_plates(): void
    {
        $this->client();
        $this->client(['plate' => 'XYZ9876']);

        $this->get('/lookup?ic=900101015555')
            ->assertOk()
            ->assertDontSee('WKL5521')
            ->assertDontSee('XYZ9876');
    }

    public function test_ic_and_plate_together_show_the_policy(): void
    {
        $this->client();

        $this->get('/lookup?ic=900101015555&plate=wkl 5521')
            ->assertOk()
            ->assertSee('AHMAD BIN ALI')
            ->assertSee('1,000.00');
    }

    public function test_the_nett_premium_is_never_shown_to_the_public(): void
    {
        $this->client();

        $this->get('/lookup?ic=900101015555&plate=WKL5521')
            ->assertOk()
            ->assertDontSee('876.54')
            ->assertDontSee('Nett Premium');
    }

    public function test_the_lookup_is_rate_limited(): void
    {
        $this->client();

        for ($i = 0; $i < 10; $i++) {
            $this->get('/lookup?ic=9001010155' . str_pad($i, 2, '0', STR_PAD_LEFT) . '&plate=WKL5521')->assertOk();
        }

        $this->get('/lookup?ic=900101015599&plate=WKL5521')->assertStatus(429);
    }
}
