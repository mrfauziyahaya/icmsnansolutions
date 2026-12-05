<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Invoice PDFs carry the client's name, MyKad, phone, address and premiums.
 * They used to sit on the public disk under sequential names
 * (/storage/invoices/INV-2026-0001.pdf), so anyone could download every one.
 * They now live on the private disk and only staff can fetch them.
 */
class InvoicePrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
    }

    private function client(): Client
    {
        return Client::create([
            'name'              => 'AHMAD BIN ALI',
            'phone'             => '0123456789',
            'category'          => 'motor',
            'plate'             => 'ABC1234',
            'insurance_company' => 'Zurich',
            'nettpremium'       => 900,
            'premium'           => 1000,
            'road_tax_price'    => 90,
            'mykad_companyno'   => '900101015555',
            'inception_date'    => '2026-01-01',
            'expiry_date'       => '2026-12-31',
        ]);
    }

    private function legacyInvoice(string $number = 'INV-2026-0001'): Invoice
    {
        $path = "invoices/{$number}.pdf";
        Storage::disk('public')->put($path, '%PDF-legacy');

        return Invoice::create([
            'invoice_number' => $number,
            'client_id'      => $this->client()->client_id,
            'type'           => 'new_policy',
            'nett_premium'   => 900,
            'premium'        => 1000,
            'road_tax_price' => 90,
            'total_amount'   => 1090,
            'issued_at'      => now(),
            'pdf_path'       => $path,
        ]);
    }

    public function test_a_new_invoice_pdf_is_written_to_the_private_disk_only(): void
    {
        $invoice = app(InvoiceService::class)->generate($this->client(), 'new_policy');

        Storage::disk('local')->assertExists($invoice->pdf_path);
        Storage::disk('public')->assertMissing($invoice->pdf_path);
    }

    public function test_a_guest_cannot_download_an_invoice(): void
    {
        $invoice = app(InvoiceService::class)->generate($this->client(), 'new_policy');

        $this->get(route('invoices.download', $invoice))->assertRedirect(route('login'));
    }

    public function test_staff_can_download_an_invoice(): void
    {
        $invoice = app(InvoiceService::class)->generate($this->client(), 'new_policy');

        $this->actingAs(User::factory()->create())
            ->get(route('invoices.download', $invoice))
            ->assertOk()
            ->assertDownload($invoice->invoice_number . '.pdf');
    }

    public function test_downloading_a_legacy_public_invoice_moves_it_to_the_private_disk(): void
    {
        $invoice = $this->legacyInvoice();

        $this->actingAs(User::factory()->create())
            ->get(route('invoices.download', $invoice))
            ->assertOk();

        Storage::disk('local')->assertExists($invoice->pdf_path);
        Storage::disk('public')->assertMissing($invoice->pdf_path);
    }

    public function test_the_command_moves_every_public_invoice_and_can_run_twice(): void
    {
        $a = $this->legacyInvoice('INV-2026-0001');
        $b = $this->legacyInvoice('INV-2026-0002');

        $this->artisan('invoices:make-private')->assertSuccessful();
        $this->artisan('invoices:make-private')->assertSuccessful();

        foreach ([$a, $b] as $invoice) {
            Storage::disk('local')->assertExists($invoice->pdf_path);
            Storage::disk('public')->assertMissing($invoice->pdf_path);
        }
        $this->assertSame('%PDF-legacy', Storage::disk('local')->get($a->pdf_path));
    }
}
