<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * A client's policy document (cover note, IC copy) used to be stored on the
 * public disk, reachable by anyone with its URL forever, and a replaced one
 * was never deleted. Documents now live on the private disk: staff open them
 * through an authenticated route, a customer through a short-lived signed
 * link handed out only after the IC + plate lookup matched.
 */
class ClientDocumentPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Http::fake(); // WhatsApp sends on create/update
    }

    private function client(array $attrs = []): Client
    {
        return Client::create(array_merge([
            'name'              => 'AHMAD BIN ALI',
            'phone'             => '0123456789',
            'category'          => 'motor',
            'plate'             => 'WKL5521',
            'insurance_company' => 'Zurich',
            'nettpremium'       => 900,
            'premium'           => 1000,
            'mykad_companyno'   => '900101015555',
            'inception_date'    => '2026-01-01',
            'expiry_date'       => '2026-12-31',
        ], $attrs));
    }

    private function legacyClient(string $path = 'documents/old.pdf'): Client
    {
        Storage::disk('public')->put($path, '%PDF-legacy');

        return $this->client([
            'document_name'        => 'covernote.pdf',
            'document_path'        => $path,
            'document_type'        => 'application/pdf',
            'document_uploaded_at' => now(),
        ]);
    }

    private function staff(): User
    {
        return User::factory()->create();
    }

    private function formFields(array $overrides = []): array
    {
        return array_merge([
            'name'              => 'AHMAD BIN ALI',
            'phone'             => '0123456789',
            'category'          => 'motor',
            'plate'             => 'WKL5521',
            'vehicle_model'     => 'MYVI',
            'address1'          => 'NO 1',
            'insurance_company' => 'Zurich',
            'nettpremium'       => 900,
            'premium'           => 1000,
            'mykad_companyno'   => '900101015555',
            'inception_date'    => '2026-01-01',
            'expiry_date'       => '2026-12-31',
        ], $overrides);
    }

    public function test_an_uploaded_document_is_stored_on_the_private_disk(): void
    {
        $this->actingAs($this->staff())
            ->post(route('clients.store'), $this->formFields([
                'document' => UploadedFile::fake()->create('covernote.pdf', 10, 'application/pdf'),
            ]))
            ->assertSessionHasNoErrors();

        $client = Client::firstOrFail();
        Storage::disk('local')->assertExists($client->document_path);
        Storage::disk('public')->assertMissing($client->document_path);
    }

    public function test_replacing_a_document_deletes_the_old_file(): void
    {
        $client = $this->legacyClient();

        $this->actingAs($this->staff())
            ->put(route('clients.update', $client), $this->formFields([
                'status'   => 'Active',
                'document' => UploadedFile::fake()->create('new.pdf', 10, 'application/pdf'),
            ]))
            ->assertSessionHasNoErrors();

        Storage::disk('public')->assertMissing('documents/old.pdf');
        Storage::disk('local')->assertMissing('documents/old.pdf');
        Storage::disk('local')->assertExists($client->fresh()->document_path);
    }

    public function test_a_guest_cannot_open_a_document_through_the_staff_route(): void
    {
        $client = $this->legacyClient();

        $this->get(route('clients.document', $client))->assertRedirect(route('login'));
    }

    public function test_staff_can_open_a_document_and_a_legacy_one_is_moved_private(): void
    {
        $client = $this->legacyClient();

        $this->actingAs($this->staff())
            ->get(route('clients.document', $client))
            ->assertOk();

        Storage::disk('local')->assertExists('documents/old.pdf');
        Storage::disk('public')->assertMissing('documents/old.pdf');
    }

    public function test_the_lookup_page_links_the_document_with_a_signed_url_only(): void
    {
        $client = $this->legacyClient();

        $this->get('/lookup?ic=900101015555&plate=WKL5521')
            ->assertOk()
            ->assertDontSee('storage/documents/old.pdf')
            ->assertSee('signature=', false);
    }

    public function test_the_customer_document_link_needs_a_valid_signature(): void
    {
        $client = $this->legacyClient();

        $this->get(route('lookup.document', $client))->assertForbidden();

        $this->get(URL::temporarySignedRoute('lookup.document', now()->addMinutes(30), $client))
            ->assertOk();
    }

    public function test_the_command_moves_every_public_document_and_can_run_twice(): void
    {
        $a = $this->legacyClient('documents/a.pdf');
        $b = $this->legacyClient('documents/b.pdf');

        $this->artisan('clients:make-documents-private')->assertSuccessful();
        $this->artisan('clients:make-documents-private')->assertSuccessful();

        foreach (['documents/a.pdf', 'documents/b.pdf'] as $path) {
            Storage::disk('local')->assertExists($path);
            Storage::disk('public')->assertMissing($path);
        }
    }
}
