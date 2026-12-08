<?php

namespace Tests\Feature;

use App\Models\PlatformFeeInvoice;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsPlatform;
use Tests\TestCase;

/**
 * The invoice and receipt links on Registration & Fees open on their own (the browser sends no
 * bearer token with them), and give a PDF even when QPay's document service is unavailable.
 */
class FeeDocumentDownloadTest extends TestCase
{
    use BuildsPlatform;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config([
            'services.qpay.driver' => 'api',
            'services.qpay.initiate_url' => 'http://qpay.test/api/payment/initiate',
            'services.qpay.base_url' => 'http://qpay.test/api',
            'services.qpay.invoice_url' => '',
            'services.qpay.receipt_url' => '',
        ]);
        Setting::put('platform_fee_enabled', true);
        Setting::put('platform_fee_amount', 100000);
    }

    /** The links the page hands out for a paid QPay invoice. */
    private function pageLinks(): array
    {
        $tsp = $this->tspInstitution();
        $inputter = $this->tspUser($tsp, User::INPUTTER);
        $shownId = $this->actingAs($inputter, 'api')->getJson(route('tsp.registration.show'))->assertOk()->json('data.invoice.id');
        $tsp->feeInvoices()->whereKeyNot($shownId)->delete();
        $invoice = PlatformFeeInvoice::findOrFail($shownId);
        $invoice->forceFill(['method' => 'qpay', 'gateway_reference' => 'PAY-WWNUWA'])->save();
        app(\App\Services\PlatformFeeService::class)->markAsPaid($invoice, 'PAY-WWNUWA');

        $inputter = $inputter->fresh();
        $page = $this->actingAs($inputter, 'api')->getJson(route('tsp.registration.show'))->assertOk()->json('data');
        $receipt = $this->actingAs($inputter, 'api')->getJson(route('tsp.registration.receipt', $invoice))->assertOk()->json('data.invoice');
        $row = collect($page['invoices'])->firstWhere('id', $invoice->id);

        // Each link is then opened by the browser on its own, with no bearer token.
        $this->app['auth']->forgetGuards();

        return [
            'summary invoice' => $page['invoice']['invoice_pdf_url'],
            'summary receipt' => $page['invoice']['receipt_pdf_url'],
            'history invoice' => $row['invoice_pdf_url'],
            'receipt page pdf' => $receipt['receipt_pdf_url'],
        ];
    }

    public function test_every_invoice_and_receipt_link_gives_qpays_pdf(): void
    {
        Http::fake([
            'qpay.test/api/payment/invoice/*' => Http::response('%PDF-1.7 qpay invoice', 200, ['Content-Type' => 'application/pdf']),
            'qpay.test/api/payment/receipt/*' => Http::response('%PDF-1.7 qpay receipt', 200, ['Content-Type' => 'application/pdf']),
        ]);

        foreach ($this->pageLinks() as $button => $url) {
            $this->assertNotEmpty($url, "$button has no link");
            $response = $this->get($url);
            $response->assertOk();
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'), $button);
            $this->assertStringContainsString(str_contains($button, 'invoice') ? 'qpay invoice' : 'qpay receipt', $response->getContent(), $button);
        }
    }

    public function test_the_links_fall_back_to_the_platforms_own_pdf_when_qpay_is_down(): void
    {
        Http::fake(['*' => Http::response('Server error', 500)]);

        foreach ($this->pageLinks() as $button => $url) {
            $response = $this->get($url);
            $response->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent(), $button);
        }
    }

    public function test_a_tampered_link_is_refused(): void
    {
        Http::fake(['*' => Http::response('Server error', 500)]);
        $links = $this->pageLinks();

        $this->get(str_replace('/invoice-pdf?', '/receipt-pdf?', $links['summary invoice']))->assertForbidden();
    }
}
