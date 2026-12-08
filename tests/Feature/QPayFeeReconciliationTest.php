<?php

namespace Tests\Feature;

use App\Models\PlatformFeeInvoice;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsPlatform;
use Tests\TestCase;

/**
 * Platform fee payments confirmed by QPay are recorded server-side, whatever happens to the
 * payer's session; an unauthenticated webhook can never mark a fee paid on its own say-so.
 */
class QPayFeeReconciliationTest extends TestCase
{
    use BuildsPlatform;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Accept' => 'application/json']);
        Notification::fake();
        Cache::flush();
        config([
            'services.qpay.driver' => 'api',
            'services.qpay.app_id' => '30',
            'services.qpay.username' => 'app_user',
            'services.qpay.password' => 'secret',
            'services.qpay.initiate_url' => 'http://qpay.test/api/payment/initiate',
            'services.qpay.base_url' => 'http://qpay.test/api',
            'services.qpay.url' => 'http://qpay.test/api/payment/initiate',
        ]);
        Setting::put('platform_fee_enabled', true);
        Setting::put('platform_fee_amount', 250000);
    }

    /** An unpaid invoice whose QPay payment was started with the given reference. */
    private function startedPayment(string $reference): PlatformFeeInvoice
    {
        $tsp = $this->tspInstitution();
        $this->tspUser($tsp, User::INPUTTER);
        $invoice = app(\App\Services\PlatformFeeService::class)->createInvoice($tsp);
        $invoice->forceFill(['method' => 'qpay', 'gateway_reference' => $reference])->save();

        return $invoice;
    }

    private function verifyAnswers(array $byReference): void
    {
        $fakes = [];
        foreach ($byReference as $reference => $status) {
            $fakes['qpay.test/api/payment/verify/'.$reference] = $status === null
                ? Http::response(['status' => 'error', 'message' => 'Transaction not found'], 404)
                : Http::response(['status' => 'success', 'data' => ['reference' => $reference, 'status' => $status, 'amount' => 250000]]);
        }
        Http::fake($fakes + ['*' => Http::response(['status' => 'error'], 404)]);
    }

    public function test_a_forged_successful_webhook_pays_nothing(): void
    {
        $victim = $this->startedPayment('PAY-VICTIM-1');
        $this->verifyAnswers(['PAY-VICTIM-1' => 'pending', 'PAY-MADE-UP' => null]);

        // A made-up reference, and the victim's own reference before they have paid.
        foreach (['PAY-MADE-UP', 'PAY-VICTIM-1'] as $reference) {
            $this->post(route('webhooks.qpay'), ['status' => 'successful', 'reference' => $reference, 'metadata' => ['invoice_id' => $victim->id]])
                ->assertOk()->assertJson(['status' => 'ignored']);
        }
        // No reference at all, only an e-mail.
        $this->post(route('webhooks.qpay'), ['status' => 'successful', 'email' => $victim->institution->email])
            ->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(PlatformFeeInvoice::UNPAID, $victim->fresh()->status);
        $this->assertNull($victim->institution->fresh()->fee_paid_until);
    }

    public function test_a_verified_webhook_pays_only_the_invoice_that_holds_its_reference(): void
    {
        $paid = $this->startedPayment('PAY-H8Y8G1ZGXO3Y');
        $other = $this->startedPayment('PAY-OTHER-2');
        $this->verifyAnswers(['PAY-H8Y8G1ZGXO3Y' => 'paid']);

        $this->post(route('webhooks.qpay'), ['status' => 'successful', 'reference' => 'PAY-H8Y8G1ZGXO3Y'])
            ->assertOk()->assertJson(['status' => 'success']);

        $this->assertSame(PlatformFeeInvoice::PAID, $paid->fresh()->status);
        $this->assertNotNull($paid->institution->fresh()->fee_paid_until);
        $this->assertSame(PlatformFeeInvoice::UNPAID, $other->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'fee.paid', 'institution_id' => $paid->institution_id]);
    }

    public function test_the_scheduled_check_records_a_payment_nobody_returned_from(): void
    {
        $paid = $this->startedPayment('PAY-SWEEP-1');
        $pending = $this->startedPayment('PAY-SWEEP-2');
        $this->verifyAnswers(['PAY-SWEEP-1' => 'paid', 'PAY-SWEEP-2' => 'pending']);

        $this->artisan('fees:reconcile')->expectsOutput('Payments recorded: 1.')->assertExitCode(0);

        $this->assertSame(PlatformFeeInvoice::PAID, $paid->fresh()->status);
        $this->assertTrue(app(\App\Services\PlatformFeeService::class)->hasFullAccess($paid->institution->fresh()));
        $this->assertSame(PlatformFeeInvoice::UNPAID, $pending->fresh()->status);
    }

    public function test_the_access_check_asks_qpay_at_most_once_a_minute(): void
    {
        $invoice = $this->startedPayment('PAY-SLOW-1');
        $this->verifyAnswers(['PAY-SLOW-1' => 'pending']);
        $fees = app(\App\Services\PlatformFeeService::class);

        foreach (range(1, 5) as $_) {
            $this->assertFalse($fees->hasFullAccess($invoice->institution->fresh()));
        }

        Http::assertSentCount(1);
    }
}
