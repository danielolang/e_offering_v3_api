<?php

namespace App\Services;

use App\Models\Institution;
use App\Models\PlatformFeeInvoice;
use App\Models\Setting;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Annual TSP/RM platform fee, decoupled from offer creation (CR s3.2 steps 7-12).
 * Switched off for the first year of launch (setting "platform_fee_enabled").
 */
class PlatformFeeService
{
    private AuditLogger $audit;

    private Notifier $notifier;

    private DocumentStore $documents;

    private QPay $qpay;

    public function __construct(AuditLogger $audit, Notifier $notifier, DocumentStore $documents, QPay $qpay)
    {
        $this->audit = $audit;
        $this->notifier = $notifier;
        $this->documents = $documents;
        $this->qpay = $qpay;
    }

    public function enabled(): bool
    {
        return (bool) Setting::get('platform_fee_enabled');
    }

    /**
     * Full access to the Transaction Sponsor modules (s3.2 step 10): registration done and,
     * while the fee is enabled, a paid year that has not lapsed.
     */
    public function hasFullAccess(Institution $institution): bool
    {
        if ($institution->isSuspended() || ! $institution->registration_completed_at) {
            return false;
        }
        if (! $this->enabled()) {
            return true;
        }

        if ($institution->fee_paid_until !== null && $institution->fee_paid_until->endOfDay()->isFuture()) {
            return true;
        }

        // If the user's session timed out during checkout, reconcile any pending QPay reference server-side.
        // This runs on most requests of an unpaid TSP, so QPay is asked at most once a minute.
        if ($this->reconcileGatewayPayment($institution, null, true)) {
            $institution->refresh();

            return $institution->fee_paid_until !== null && $institution->fee_paid_until->endOfDay()->isFuture();
        }

        return false;
    }

    /**
     * Checks QPay's server-side verify endpoint for an open QPay invoice so a completed
     * payment is still recorded even if the user's browser session expired during checkout.
     */
    public function reconcileGatewayPayment(Institution $institution, ?PlatformFeeInvoice $invoice = null, bool $throttled = false): ?PlatformFeeInvoice
    {
        if (! $this->qpay->isApiConfigured()) {
            return null;
        }

        $target = $invoice ?? $institution->feeInvoices()
            ->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
            ->where('method', 'qpay')
            ->whereNotNull('gateway_reference')
            ->latest('id')
            ->first();

        if (! $target || $target->status === PlatformFeeInvoice::PAID || empty($target->gateway_reference)) {
            return null;
        }

        if ($throttled && ! Cache::add('qpay.reconcile.'.$target->id, true, 60)) {
            return null;
        }

        $verified = $this->qpay->verify($target->gateway_reference);
        if (! $verified || ! $this->qpay->isSuccessStatus($verified['status'] ?? null)) {
            return null;
        }

        $this->markAsPaid($target, $target->gateway_reference, $verified);

        return $target->fresh();
    }

    /**
     * Scheduled (fees:reconcile): asks QPay about every open QPay invoice started in the last 30
     * days, so a completed payment is recorded even when the payer never returns to the platform
     * and the webhook does not arrive. Without this it would wait for the payer's next sign-in.
     *
     * @return int how many payments were recorded
     */
    public function reconcileOpenGatewayPayments(): int
    {
        if (! $this->qpay->isApiConfigured()) {
            return 0;
        }

        $recorded = 0;
        PlatformFeeInvoice::with('institution')
            ->where('method', 'qpay')
            ->whereNotNull('gateway_reference')
            ->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
            ->where('updated_at', '>=', now()->subDays(30))
            ->each(function (PlatformFeeInvoice $invoice) use (&$recorded) {
                if ($invoice->institution && $this->reconcileGatewayPayment($invoice->institution, $invoice)) {
                    $recorded++;
                }
            });

        return $recorded;
    }

    /**
     * Called when the fee is switched on. TSP/RMs that completed registration while it was
     * off already have full access and never had a paid period, so without this they would
     * be locked out and sent back to the payment step. Their free period counts as a covered
     * year from registration; it always runs at least the usual notice period from today,
     * so the first invoice arrives as a normal renewal instead of an immediate lock-out.
     *
     * @return int how many institutions were covered
     */
    public function coverFreePeriod(?User $admin = null): int
    {
        $notice = (int) config('eoffering.platform_fee.invoice_days_before_due', 30);
        $earliest = Carbon::today()->addDays($notice);
        $covered = 0;

        Institution::where('type', Institution::TYPE_TSP)
            ->whereNotNull('registration_completed_at')
            ->whereNull('fee_paid_until')
            ->whereNull('suspended_at')
            ->get()
            ->each(function (Institution $institution) use ($earliest, $admin, &$covered) {
                $until = $institution->registration_completed_at->copy()->startOfDay()->addYear()->subDay();
                $until = $until->lessThan($earliest) ? $earliest->copy() : $until;

                $institution->forceFill(['fee_paid_until' => $until])->save();
                $this->audit->log('fee.free_period_covered', 'Free registration period for '.$institution->name.' covered until '.$until->toDateString(), $institution, [], $admin);
                $covered++;
            });

        return $covered;
    }

    /** The invoice the TSP should pay now, created on demand. */
    public function currentInvoice(Institution $institution): ?PlatformFeeInvoice
    {
        if (! $this->enabled()) {
            return null;
        }

        $open = $institution->feeInvoices()->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
            ->latest('id')->first();
        if ($open) {
            $configured = number_format((float) Setting::get('platform_fee_amount'), 2, '.', '');
            if ($open->status === PlatformFeeInvoice::UNPAID && number_format((float) $open->amount, 2, '.', '') !== $configured) {
                $open->forceFill([
                    'amount' => $configured,
                    'gateway_reference' => null,
                    'gateway_response' => null,
                ])->save();
            }

            return $open;
        }
        if ($institution->fee_paid_until && $institution->fee_paid_until->copy()->subDays((int) config('eoffering.platform_fee.invoice_days_before_due', 30))->isFuture()) {
            return null;
        }

        return $this->createInvoice($institution);
    }

    public function createInvoice(Institution $institution): PlatformFeeInvoice
    {
        $start = $institution->fee_paid_until ? $institution->fee_paid_until->copy()->addDay() : Carbon::today();

        return $institution->feeInvoices()->create([
            'period_start' => $start,
            'period_end' => $start->copy()->addYear()->subDay(),
            'due_date' => $institution->fee_paid_until ? $institution->fee_paid_until->copy() : Carbon::today()->addDays(30),
            'amount' => (string) Setting::get('platform_fee_amount'),
            'status' => PlatformFeeInvoice::UNPAID,
        ]);
    }

    /** QPay: returns the hosted checkout URL. */
    public function startGatewayPayment(PlatformFeeInvoice $invoice, string $gateway, User $payer, string $callbackUrl): string
    {
        if ($this->reconcileGatewayPayment($invoice->institution, $invoice)) {
            $invoice->refresh();
        }
        $this->assertPayable($invoice);
        $reference = $invoice->reference.'-'.time();

        if ($gateway === 'qpay') {
            try {
                $name = $payer->name ?: ($invoice->institution->contact_name ?: $invoice->institution->name);
                $phone = $payer->phone ?: ($invoice->institution->contact_phone ?: null);
                $company = $invoice->institution->name ?: 'Institution';

                if ($this->qpay->isApiConfigured()) {
                    $trimmedName = trim($name);
                    $parts = $trimmedName !== '' ? explode(' ', $trimmedName, 2) : ['User'];
                    $firstName = $parts[0] !== '' ? $parts[0] : 'User';
                    $lastName = !empty($parts[1]) ? $parts[1] : $firstName;

                    $sep = str_contains($callbackUrl, '?') ? '&' : '?';
                    $fullCallbackUrl = str_contains($callbackUrl, 'gateway=') ? $callbackUrl : "{$callbackUrl}{$sep}gateway=qpay";

                    $initiateData = $this->qpay->initiate([
                        'amount' => (float) $invoice->amount,
                        'currency' => 'NGN',
                        'email' => $payer->email,
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'phone' => $phone,
                        'company' => $company,
                        'callback_url' => $fullCallbackUrl,
                        'metadata' => [
                            'type' => 'platform_fee',
                            'invoice_id' => $invoice->id,
                            'invoice_reference' => $invoice->reference,
                            'institution_id' => $invoice->institution_id,
                        ],
                    ]);

                    $qpayRef = $initiateData['reference'] ?: $reference;
                    $invoice->forceFill([
                        'method' => 'qpay',
                        'gateway_reference' => $qpayRef,
                        'gateway_response' => $initiateData,
                    ])->save();

                    return $initiateData['checkout_url'];
                }

                $url = $this->qpay->checkoutUrl($payer->email, $name, (string) $invoice->amount, $phone);
                $invoice->forceFill(['method' => 'qpay', 'gateway_reference' => $reference])->save();

                return $url;
            } catch (RuntimeException $e) {
                report($e);
                throw ValidationException::withMessages(['method' => 'QPay is not available at the moment. Try another payment method.']);
            }
        }

        throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
    }

    /** Verifies legacy gateway callbacks; online payment uses QPay via confirmQPayReturn. */
    public function confirmGatewayPayment(PlatformFeeInvoice $invoice, string $reference, ?string $transactionId = null): bool
    {
        return false;
    }

    /**
     * QPay returns the browser or sends a status callback. Successful status directly marks
     * the invoice as PAID, granting the institution full access immediately.
     *
     * @param  array<string, mixed>  $returned  the query parameters QPay returned with
     */
    public function confirmQPayReturn(Institution $institution, ?string $status, array $returned, ?string $reference = null): ?PlatformFeeInvoice
    {
        $ref = $reference ?: ($returned['newRef'] ?? $returned['ref'] ?? $returned['reference'] ?? null);

        if ($ref && $this->qpay->isApiConfigured()) {
            $verified = $this->qpay->verify($ref);
            if ($verified && isset($verified['status'])) {
                $status = $verified['status'];
                $returned = array_merge($returned, $verified);
            }
        }

        if (! $this->qpay->isSuccessStatus($status)) {
            return null;
        }

        $invoice = null;

        // 1. If reference passed, match by reference, gateway_reference, or baseRef
        if ($ref) {
            $baseRef = preg_replace('/-\d+$/', '', $ref);
            $invoice = $institution->feeInvoices()
                ->where(function ($q) use ($ref, $baseRef) {
                    $q->where('gateway_reference', $ref)
                        ->orWhere('reference', $ref)
                        ->orWhere('reference', $baseRef);
                })
                ->latest('id')
                ->first();

            // Also try EOFF regex if ref is like EOFF1_...
            if (! $invoice && preg_match('/EOFF_?(\d+)/i', $ref, $m)) {
                $invoice = $institution->feeInvoices()->where('id', $m[1])->first();
            }
        }

        // 2. Fallback to latest invoice of the institution initiated with QPay
        if (! $invoice) {
            $invoice = $institution->feeInvoices()
                ->where('method', 'qpay')
                ->whereNotNull('gateway_reference')
                ->latest('updated_at')
                ->first();
        }

        if (! $invoice) {
            return null;
        }

        if ($invoice->status === PlatformFeeInvoice::PAID) {
            return $invoice;
        }

        $this->markAsPaid($invoice, $ref ?: $invoice->gateway_reference, $returned);

        return $invoice->fresh();
    }

    /**
     * Handles an asynchronous webhook/notification directly from QPay's servers.
     * Successful payment directly marks the invoice as PAID without requiring admin review.
     *
     * @param  array<string, mixed>  $payload
     */
    public function processWebhookPayment(?string $reference, ?string $status, array $payload, ?string $email = null): ?PlatformFeeInvoice
    {
        // The webhook is unauthenticated, so with the QPay API available only QPay's own answer
        // counts: the status and invoice details posted to us are never trusted, and a verified
        // payment can only pay the invoice it was started for (see the matching below).
        $strict = $this->qpay->isApiConfigured();
        if ($strict) {
            $verified = $reference ? $this->qpay->verify($reference) : null;
            if (! $verified || ! $this->qpay->isSuccessStatus($verified['status'] ?? null)) {
                return null;
            }
            $status = $verified['status'];
            $payload = array_merge($payload, $verified, ['metadata' => $verified['metadata'] ?? []]);
        }

        if (! $this->qpay->isSuccessStatus($status)) {
            return null;
        }

        $invoice = null;

        // Check if this payment reference was already recorded as PAID (idempotent / retry safe)
        if ($reference) {
            $already = PlatformFeeInvoice::where('gateway_reference', $reference)
                ->where('status', PlatformFeeInvoice::PAID)
                ->first();
            if ($already) {
                return $already;
            }
        }

        // Match by metadata if provided
        $meta = $payload['metadata'] ?? [];
        if (!empty($meta['invoice_id'])) {
            $invoice = PlatformFeeInvoice::where('id', $meta['invoice_id'])
                ->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
                ->first();
        } elseif (!empty($meta['invoice_reference'])) {
            $invoice = PlatformFeeInvoice::where('reference', $meta['invoice_reference'])
                ->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
                ->first();
        }

        // A verified payment pays the invoice that holds its reference, or the one QPay's own
        // metadata names; nothing looser.
        if ($strict) {
            $open = [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW];
            $invoice = $invoice ?? PlatformFeeInvoice::where('gateway_reference', $reference)->whereIn('status', $open)->first();
            if (! $invoice) {
                return null;
            }
            $this->markAsPaid($invoice, $reference, $payload);

            return $invoice->fresh();
        }

        // Legacy QPay (no verify API). 1. Try matching by exact gateway_reference or reference
        if (! $invoice && $reference) {
            $baseRef = preg_replace('/-\d+$/', '', $reference);
            $invoice = PlatformFeeInvoice::whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
                ->where(function ($q) use ($reference, $baseRef) {
                    $q->where('gateway_reference', $reference)
                        ->orWhere('reference', $reference)
                        ->orWhere('reference', $baseRef);
                })
                ->first();

            // 2. Try extracting invoice ID from QPay reference prefix like EOFF1_... or EOFF_1_...
            if (! $invoice && preg_match('/EOFF_?(\d+)/i', $reference, $m)) {
                $invoice = PlatformFeeInvoice::where('id', $m[1])
                    ->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
                    ->first();

                // Or matching by institution ID
                if (! $invoice) {
                    $invoice = PlatformFeeInvoice::where('institution_id', $m[1])
                        ->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::REJECTED, PlatformFeeInvoice::PENDING_REVIEW])
                        ->latest('id')
                        ->first();
                }
            }
        }

        // No looser matching (by e-mail, or "the latest QPay invoice of any institution"): an
        // unauthenticated request could otherwise mark another institution's fee as paid.

        if (! $invoice) {
            return null;
        }

        if ($invoice->status === PlatformFeeInvoice::PAID) {
            return $invoice;
        }

        $this->markAsPaid($invoice, $reference ?: $invoice->gateway_reference, $payload);

        return $invoice->fresh();
    }

    public function submitBankTransfer(PlatformFeeInvoice $invoice, UploadedFile $evidence, ?string $reference): void
    {
        $this->assertPayable($invoice);
        $this->documents->delete($invoice->evidence_path);
        $invoice->forceFill([
            'method' => 'bank_transfer',
            'gateway_reference' => $reference,
            'evidence_path' => $this->documents->store($evidence, 'fees/'.$invoice->institution_id),
            'status' => PlatformFeeInvoice::PENDING_REVIEW,
            'paid_at' => now(),
            'review_comment' => null,
        ])->save();
        $this->submitted($invoice);
    }

    /**
     * Marks an invoice as PAID directly, updates the institution's fee_paid_until,
     * clears suspension, logs audit, and notifies the TSP.
     */
    public function markAsPaid(PlatformFeeInvoice $invoice, ?string $reference = null, ?array $gatewayResponse = null, ?User $admin = null): void
    {
        $invoice->forceFill([
            'status' => PlatformFeeInvoice::PAID,
            'gateway_reference' => $reference ?: $invoice->gateway_reference,
            'gateway_response' => $gatewayResponse ?: $invoice->gateway_response,
            'paid_at' => $invoice->paid_at ?: now(),
            'reviewed_by' => $admin?->id,
            'reviewed_at' => now(),
            'review_comment' => null,
        ])->save();

        $institution = $invoice->institution;
        $paidUntil = $institution->fee_paid_until && $institution->fee_paid_until->greaterThan($invoice->period_end)
            ? $institution->fee_paid_until : $invoice->period_end;

        $institution->forceFill([
            'fee_paid_until' => $paidUntil,
            'suspended_at' => null,
            'status' => $institution->status === Institution::STATUS_SUSPENDED ? Institution::STATUS_APPROVED : $institution->status,
        ])->save();

        $action = $admin ? 'fee.approved' : 'fee.paid';
        $desc = $admin
            ? 'Approved platform fee '.$invoice->reference.' for '.$institution->name
            // The display name ("QPay"), not the stored method key ("qpay").
            : 'Payment confirmed for platform fee '.$invoice->reference.' ('.(config('eoffering.platform_fee.gateways.'.($invoice->method ?? 'qpay')) ?? $invoice->method).')';

        $this->audit->log($action, $desc, $invoice, [], $admin);

        $this->notifier->send(
            $this->notifier->tspUsers($institution->id),
            'Platform fee payment confirmed',
            'Your platform fee payment '.$invoice->reference.' is confirmed. Your receipt is ready and you have full access until '.$paidUntil->format('F j, Y').'.',
            frontendUrl('/tsp/registration/fee/'.$invoice->id.'/receipt')
        );
    }

    /** s3.2 steps 8-10. */
    public function approve(PlatformFeeInvoice $invoice, User $admin): void
    {
        $this->markAsPaid($invoice, null, null, $admin);
    }

    public function reject(PlatformFeeInvoice $invoice, User $admin, string $comment): void
    {
        $invoice->forceFill([
            'status' => PlatformFeeInvoice::REJECTED, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_comment' => $comment,
        ])->save();
        $this->audit->log('fee.rejected', 'Rejected platform fee '.$invoice->reference, $invoice, ['comment' => $comment], $admin);
        $this->notifier->send(
            $this->notifier->tspUsers($invoice->institution_id),
            'Platform fee payment not confirmed',
            'FMDQ could not confirm payment '.$invoice->reference.'. Comment: '.$comment,
            frontendUrl('/tsp/registration')
        );
    }

    /**
     * Scheduled daily (s3.2 steps 11-12): renewal invoices ahead of the due date and
     * suspension of TSPs whose fee lapsed; payment approval reinstates them.
     *
     * @return array{invoiced: int, suspended: int}
     */
    public function runRenewals(): array
    {
        $invoiced = 0;
        $suspended = 0;
        if (! $this->enabled()) {
            return compact('invoiced', 'suspended');
        }

        $leadDays = (int) config('eoffering.platform_fee.invoice_days_before_due', 30);
        $tsps = Institution::where('type', Institution::TYPE_TSP)
            ->whereIn('status', [Institution::STATUS_APPROVED, Institution::STATUS_SUSPENDED])
            ->whereNotNull('fee_paid_until')->get();

        foreach ($tsps as $institution) {
            $hasOpen = $institution->feeInvoices()->whereIn('status', [PlatformFeeInvoice::UNPAID, PlatformFeeInvoice::PENDING_REVIEW, PlatformFeeInvoice::REJECTED])->exists();

            if (! $hasOpen && $institution->fee_paid_until->copy()->subDays($leadDays)->lessThanOrEqualTo(Carbon::today())) {
                $invoice = $this->createInvoice($institution);
                $invoiced++;
                $this->notifier->send(
                    $this->notifier->tspUsers($institution->id),
                    'Annual platform fee invoice '.$invoice->reference,
                    'Your e-Offering platform fee for '.$invoice->period_start->format('F j, Y').' to '.$invoice->period_end->format('F j, Y').' is due on '.$invoice->due_date->format('F j, Y').'.',
                    frontendUrl('/tsp/registration')
                );
            }

            if ($institution->fee_paid_until->endOfDay()->isPast() && ! $institution->suspended_at) {
                $institution->forceFill(['suspended_at' => now(), 'status' => Institution::STATUS_SUSPENDED])->save();
                $suspended++;
                $this->audit->log('fee.suspended', 'Suspended '.$institution->name.' for an unpaid platform fee', $institution, [], null);
                $this->notifier->send(
                    $this->notifier->tspUsers($institution->id),
                    'e-Offering access suspended',
                    'Your platform fee was not paid by the due date, so access to the Transaction Sponsor modules is suspended. Access is restored as soon as payment is confirmed.',
                    frontendUrl('/tsp/registration')
                );
            }
        }

        return compact('invoiced', 'suspended');
    }

    private function assertPayable(PlatformFeeInvoice $invoice): void
    {
        if (! $invoice->isOpen()) {
            throw ValidationException::withMessages(['invoice' => 'This invoice is not awaiting payment.']);
        }
    }

    private function submitted(PlatformFeeInvoice $invoice): void
    {
        $this->audit->log('fee.submitted', 'Submitted payment for platform fee '.$invoice->reference.' ('.$invoice->method.')', $invoice);
        $this->notifier->send(
            $this->notifier->admins(),
            'Platform fee payment to review',
            optional($invoice->institution)->name.' submitted payment '.$invoice->reference.' by '.str_replace('_', ' ', (string) $invoice->method).'.',
            frontendUrl('/admin/fees')
        );
    }

    /**
     * Streams the QPay PDF when available, falling back to a locally generated DomPDF
     * document if the external gateway PDF endpoint is unavailable.
     */
    public function renderPdf(PlatformFeeInvoice $invoice, string $kind, bool $download = false): \Symfony\Component\HttpFoundation\Response
    {
        if (! empty($invoice->gateway_reference)) {
            try {
                return $kind === 'receipt'
                    ? $this->qpay->streamReceiptPdf($invoice->gateway_reference, $download)
                    : $this->qpay->streamInvoicePdf($invoice->gateway_reference, $download);
            } catch (\Throwable $e) {
                // Fall back to local PDF rendering when QPay's PDF service is unavailable.
            }
        }

        $invoice->loadMissing(['institution', 'reviewer:id,name']);
        $prefix = $kind === 'receipt' ? 'receipt' : 'invoice';
        $filename = $prefix.'-'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $invoice->reference).'.pdf';
        $pdf = Pdf::loadView('pdfs.platform-fee', [
            'invoice' => $invoice,
            'kind' => $kind,
        ]);

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }
}
