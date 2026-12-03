<?php

namespace App\Services\Payments;

use App\Models\Organization;
use App\Models\Subscription;
use App\Models\Invoice;
use App\Models\Plan;
use App\Services\InvoiceService;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * PlatformPaymentService - Orchestrate invoice/payment/subscription flow
 * 
 * This service orchestrates the payment flow for platform subscriptions:
 * 1. Create Invoice
 * 2. Initialize Payment
 * 3. Verify Payment
 * 4. Activate Subscription
 * 
 * It delegates to InvoiceService and SubscriptionService for business logic.
 */
class PlatformPaymentService
{
    private PaymentProviderInterface $provider;
    private InvoiceService $invoiceService;
    private SubscriptionService $subscriptionService;
    private PlanService $planService;

    public function __construct(
        PaymentProviderInterface $provider,
        InvoiceService $invoiceService,
        SubscriptionService $subscriptionService,
        PlanService $planService
    ) {
        $this->provider = $provider;
        $this->invoiceService = $invoiceService;
        $this->subscriptionService = $subscriptionService;
        $this->planService = $planService;
    }

    /**
     * Start a self-serve checkout for a paid plan.
     *
     * The Organization is resolved server-side by the caller and is the single
     * source of ownership — no client-supplied Organization or Provider id is
     * ever trusted here.
     *
     * The Organization-owned subscription is created in `pending_payment`: a
     * NON-live, NOT access-granting state that means "awaiting payment". It is
     * deliberately not in Subscription::LIVE_STATUSES, so an unpaid checkout
     * does not occupy the one-live slot, does not block a retry or the one-time
     * free trial, and cannot be mistaken for the Organization's canonical
     * subscription. It still satisfies the invoices.subscription_id invariant
     * (every invoice belongs to a subscription) and lets the existing lifecycle
     * activate it on verified payment (InvoiceService::markAsPaid() →
     * activateSubscription()). No access is granted — and no subscription is
     * ever activated — until the gateway verifies the payment server-side.
     *
     * Everything (subscription, invoice, gateway hand-off) happens in one
     * transaction: if the gateway cannot be reached, nothing is left behind.
     *
     * @return array{success: bool, plan: array, billing_cycle: string, amount: float, currency: string, subscription_id: string, invoice_id: string, invoice_number: string, payment_link: string, reference: string, provider_reference: string}
     */
    public function startSubscriptionCheckout(
        Organization $organization,
        string $planId,
        string $billingCycle,
        string $customerEmail,
        ?string $customerName = null,
        ?string $customerPhone = null
    ): array {
        if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['Billing cycle must be monthly or yearly.'],
            ]);
        }

        return DB::transaction(function () use ($organization, $planId, $billingCycle, $customerEmail, $customerName, $customerPhone) {
            // An Organization may only hold one live subscription. An existing
            // live subscription is a plan change (Membership change-plan), not a
            // checkout — this makes a duplicate request safe.
            if ($this->subscriptionService->hasLiveSubscription($organization->id)) {
                throw new ConflictHttpException('This organisation already has an active subscription.');
            }

            // Resolve the plan from the global catalogue for THIS Organization's
            // provider type. Prices are read from the catalogue — never the client.
            $representativeProvider = $organization->providers()->orderBy('created_at')->first();
            $providerType = $representativeProvider?->providerTypeKey();
            $plan = $this->planService->getPlanById($planId);

            if (!$plan || !$plan->is_active) {
                throw ValidationException::withMessages([
                    'plan_id' => ['The selected plan is not available.'],
                ]);
            }

            if ($providerType) {
                $available = $this->planService->getActivePlansByProvider($providerType)->contains('id', $plan->id);
                if (!$available) {
                    throw ValidationException::withMessages([
                        'plan_id' => ['The selected plan is not available for this organisation.'],
                    ]);
                }
            }

            $amount = $billingCycle === 'yearly' ? $plan->yearly_price : $plan->monthly_price;

            if ($amount === null || (float) $amount <= 0) {
                throw ValidationException::withMessages([
                    'plan_id' => ['The selected plan has no price for that billing cycle.'],
                ]);
            }

            $subscription = $this->subscriptionService->createSubscription([
                'organization_id' => $organization->id,
                'plan_id'         => $plan->id,
                'status'          => Subscription::STATUS_PENDING_PAYMENT,
                'billing_cycle'   => $billingCycle,
                'starts_at'       => now(),
            ]);

            $invoice = $this->invoiceService->generateInvoice([
                'provider_id'     => $representativeProvider?->id,
                'subscription_id' => $subscription->id,
                'status'          => 'pending',
                'currency'        => 'UGX',
                'subtotal'        => $amount,
                'tax'             => 0,
                'discount'        => 0,
                'total'           => $amount,
                'due_date'        => now()->addDay(),
                'line_items'      => [
                    [
                        'description' => "{$plan->name} Plan ({$billingCycle})",
                        'quantity'    => 1,
                        'unit_price'  => $amount,
                        'total'       => $amount,
                    ],
                ],
                'metadata' => [
                    'kind'            => 'subscription_checkout',
                    'organization_id' => $organization->id,
                    'plan_id'         => $plan->id,
                    'subscription_id' => $subscription->id,
                    'billing_cycle'   => $billingCycle,
                ],
            ]);

            $result = $this->initializeInvoicePayment(
                $invoice,
                $customerEmail,
                $customerName,
                $customerPhone,
                [
                    'organization_id' => $organization->id,
                    'plan_id'         => $plan->id,
                ],
                config('services.flutterwave.redirect_url') ?: (config('app.url') . '/billing/payment/callback')
            );

            return [
                'success'            => true,
                'plan'               => [
                    'id'   => $plan->id,
                    'name' => $plan->name,
                    'slug' => $plan->slug,
                ],
                'billing_cycle'      => $billingCycle,
                'amount'             => (float) $invoice->total,
                'currency'           => $invoice->currency,
                'subscription_id'    => $subscription->id,
                'invoice_id'         => $invoice->id,
                'invoice_number'     => $invoice->invoice_number,
                'payment_link'       => $result['payment_link'],
                'reference'          => $result['reference'],
                'provider_reference' => $result['provider_reference'],
            ];
        });
    }

    /**
     * Describe the Organization's resumable unpaid checkout, if any.
     *
     * This is the backend source of truth for "this Organization started a
     * paid-plan checkout but has not paid yet" — it lets the frontend offer
     * "Continue payment" after the browser/session is lost, instead of relying
     * on client storage. It is a pure read: it never touches the gateway and
     * never creates a subscription or invoice.
     *
     * A checkout is resumable while its `pending_payment` subscription exists
     * and its invoice is still unpaid. Once the payment is verified the invoice
     * becomes `paid` (and the subscription live), or the abandoned-checkout
     * sweep retires the subscription — either way this returns null.
     *
     * @return array{plan: array{id:string,name:string,slug:?string}|null, billing_cycle: string, amount: float, currency: string, subscription_id: string, invoice_id: string, invoice_number: string, reference: ?string, payment_link: ?string}|null
     */
    public function getPendingCheckout(Organization $organization): ?array
    {
        $subscription = $this->subscriptionService->getPendingCheckoutSubscription($organization->id);

        if (!$subscription) {
            return null;
        }

        $invoice = Invoice::where('subscription_id', $subscription->id)
            ->where('status', 'pending')
            ->latest('created_at')
            ->first();

        if (!$invoice) {
            return null;
        }

        $plan = $subscription->plan;

        return [
            'plan'            => $plan ? [
                'id'   => $plan->id,
                'name' => $plan->name,
                'slug' => $plan->slug,
            ] : null,
            'billing_cycle'   => $subscription->billing_cycle,
            'amount'          => (float) $invoice->total,
            'currency'        => $invoice->currency,
            'subscription_id' => $subscription->id,
            'invoice_id'      => $invoice->id,
            'invoice_number'  => $invoice->invoice_number,
            'reference'       => $invoice->metadata['payment_reference'] ?? null,
            // Hint only: the stored link may be stale. The frontend re-initialises
            // a fresh link for the SAME invoice when the buyer continues.
            'payment_link'    => $invoice->metadata['payment_link'] ?? null,
        ];
    }

    /**
     * Initialize payment for a subscription invoice.
     *
     * @param string $invoiceId
     * @param string $customerEmail
     * @param string $customerName
     * @param string|null $customerPhone
     * @return array
     */
    public function initializeSubscriptionPayment(
        string $invoiceId,
        string $customerEmail,
        string $customerName,
        ?string $customerPhone = null
    ): array {
        $invoice = Invoice::findOrFail($invoiceId);

        return $this->initializeInvoicePayment($invoice, $customerEmail, $customerName, $customerPhone);
    }

    /**
     * The single canonical gateway-initialisation implementation for a
     * subscription invoice.
     *
     * Both public entry points delegate here so they cannot diverge:
     *  • startSubscriptionCheckout() — the plan-based self-serve checkout that
     *    creates the subscription + invoice first, then calls this; and
     *  • initializeSubscriptionPayment() — invoice-based (re)initialisation for
     *    an existing invoice.
     *
     * It owns the shared gateway behaviour: the reference format, the payment
     * payload (title, description, redirect), the provider call, and recording
     * the returned references on the invoice. `$metadata` carries the
     * entry-point–specific extras; `$redirectUrl` preserves each caller's
     * existing redirect while defaulting to the standard callback.
     */
    private function initializeInvoicePayment(
        Invoice $invoice,
        string $customerEmail,
        ?string $customerName,
        ?string $customerPhone,
        array $metadata = [],
        ?string $redirectUrl = null
    ): array {
        if ($invoice->status === 'paid') {
            throw new \Exception('Invoice is already paid');
        }

        $reference = 'SUB-' . strtoupper(Str::random(12));

        $result = $this->provider->initializePayment([
            'reference'     => $reference,
            'amount'        => (float) $invoice->total,
            'currency'      => $invoice->currency,
            'email'         => $customerEmail,
            'customer_name' => $customerName,
            'phone'         => $customerPhone,
            'title'         => 'Tybuel Subscription Payment',
            'description'   => "Payment for invoice {$invoice->invoice_number}",
            'metadata'      => array_merge([
                'invoice_id'      => $invoice->id,
                'invoice_number'  => $invoice->invoice_number,
                'subscription_id' => $invoice->subscription_id,
                'type'            => 'subscription_payment',
            ], $metadata),
            'redirect_url'  => $redirectUrl ?: config('app.url') . '/billing/payment/callback',
        ]);

        // Store the payment reference (and last hand-off link) on the invoice so
        // the checkout can be described back to the client for recovery.
        $invoice->update([
            'metadata' => array_merge($invoice->metadata ?? [], [
                'payment_reference'  => $result['reference'],
                'provider_reference' => $result['provider_reference'],
                'payment_provider'   => $this->provider->getProviderName(),
                'payment_link'       => $result['payment_link'] ?? null,
            ]),
        ]);

        return $result;
    }

    /**
     * Verify a subscription payment and update the invoice/subscription.
     *
     * Only the gateway's server-side verification can activate a subscription —
     * a redirect or success query parameter never reaches here. The paid amount
     * and currency must match the invoice exactly, and (when the caller is an
     * authenticated Organization member) the invoice must belong to that
     * Organization.
     *
     * @param string      $reference
     * @param string|null $expectedOrganizationId Authenticated caller's Organization,
     *        when known. Null for signature-verified webhook callbacks, where the
     *        invoice itself carries the owning Organization.
     * @return array
     */
    public function verifySubscriptionPayment(string $reference, ?string $expectedOrganizationId = null): array
    {
        $verificationResult = $this->provider->verifyPayment($reference);

        if (!($verificationResult['success'] ?? false)) {
            return [
                'success' => false,
                'status' => $verificationResult['status'] ?? 'failed',
                'message' => 'Payment verification failed',
            ];
        }

        return DB::transaction(function () use ($verificationResult, $reference, $expectedOrganizationId) {
            // Find invoice by payment reference in metadata
            $invoice = Invoice::where('metadata->payment_reference', $reference)->first();

            if (!$invoice) {
                throw new \Exception('Invoice not found for this payment reference');
            }

            // Organization isolation: an authenticated caller may only verify a
            // payment that belongs to their own Organization.
            $invoiceOrganizationId = $this->resolveInvoiceOrganizationId($invoice);
            if ($expectedOrganizationId !== null && $invoiceOrganizationId !== $expectedOrganizationId) {
                throw new AccessDeniedHttpException('This payment does not belong to your organisation.');
            }

            // The Organization-owned subscription is FORCE ROW LEVEL SECURITY
            // protected. An authenticated request already carries the tenant
            // context (set by the organization middleware); a signature-verified
            // webhook does not, so scope this transaction to the invoice's
            // Organization before reading or activating the subscription.
            $this->scopeOrganizationContext($invoiceOrganizationId);

            if ($invoice->status === 'paid') {
                return [
                    'success' => true,
                    'status' => 'already_paid',
                    'message' => 'Invoice already paid',
                    'invoice' => $invoice,
                ];
            }

            // The gateway's amount and currency must match the invoice exactly
            // before any subscription is touched.
            $this->assertPaymentMatchesInvoice($verificationResult, $invoice);

            // Serialise concurrent verification (webhook + poll, retries, replays)
            // on the invoice row so a single payment activates exactly once.
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->first();

            if ($invoice->status === 'paid') {
                return [
                    'success' => true,
                    'status' => 'already_paid',
                    'message' => 'Invoice already paid',
                    'invoice' => $invoice,
                ];
            }

            // Resolve (or, for a checkout, create) the Organization-owned
            // subscription this payment activates.
            $subscription = $this->resolveSubscriptionForActivation($invoice);

            $paymentData = [
                'payment_method' => $verificationResult['payment_method'] ?? 'card',
                'payment_gateway' => $this->provider->getProviderName(),
                'transaction_id' => $verificationResult['provider_reference'] ?? $reference,
                'gateway_response' => $verificationResult['data'] ?? [],
            ];

            $updatedInvoice = $this->invoiceService->markAsPaid($invoice->id, $paymentData['payment_method'], $paymentData);

            // markAsPaid() activates trialing/past_due subscriptions via
            // SubscriptionService::activateSubscription(). Refresh to observe it.
            $subscription = $subscription->fresh();

            event(new \App\Events\SubscriptionRenewed(
                $subscription->representativeProviderId(),
                $subscription->id,
                $invoice->id
            ));

            return [
                'success' => true,
                'status' => 'completed',
                'invoice' => $updatedInvoice,
                'subscription' => $subscription,
                'verification_data' => $verificationResult,
            ];
        });
    }

    /**
     * Resolve the Organization that owns an invoice.
     *
     * Checkout invoices carry the Organization in metadata; renewal/add-on
     * invoices resolve it through their subscription. Because `subscriptions` is
     * RLS-protected and a webhook has no tenant context yet, the subscription
     * fallback is a pre-tenant lookup executed on the privileged bootstrap
     * connection. This is never used to grant access — only to choose the
     * tenant whose RLS context the verification then runs under.
     */
    private function resolveInvoiceOrganizationId(Invoice $invoice): ?string
    {
        if (!empty($invoice->metadata['organization_id'])) {
            return (string) $invoice->metadata['organization_id'];
        }

        $subscription = Subscription::on(TenantBootstrap::connectionName())
            ->whereKey($invoice->subscription_id)
            ->first(['organization_id']);

        return $subscription?->organization_id;
    }

    /**
     * Scope the current transaction to an Organization's RLS context.
     *
     * SET LOCAL (is_local = true) only applies inside a transaction block, so
     * this must be called from within DB::transaction(). It is a no-op when a
     * tenant context is already established (authenticated requests) — the
     * context is only set for context-less callers such as webhooks.
     */
    private function scopeOrganizationContext(?string $organizationId): void
    {
        if ($organizationId === null || $organizationId === '') {
            return;
        }

        if ($this->currentOrganizationContext() !== '') {
            return;
        }

        DB::statement(
            "SELECT set_config('app.current_organization_id', ?, true)",
            [(string) $organizationId]
        );
    }

    /**
     * Read the Organization context currently bound to the session/transaction.
     */
    private function currentOrganizationContext(): string
    {
        try {
            $row = DB::selectOne("SELECT current_setting('app.current_organization_id', true) AS org_id");

            return (string) ($row->org_id ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Assert the gateway-verified amount and currency match the invoice.
     *
     * @throws \Exception on any mismatch — the payment must NOT activate.
     */
    private function assertPaymentMatchesInvoice(array $verificationResult, Invoice $invoice): void
    {
        $paidAmount = $verificationResult['amount'] ?? null;
        $paidCurrency = $verificationResult['currency'] ?? null;

        if ($paidAmount === null || $paidCurrency === null) {
            throw new \Exception('Payment verification did not return an amount and currency.');
        }

        if (abs((float) $paidAmount - (float) $invoice->total) > 0.01) {
            throw new \Exception('Payment amount does not match the invoice total.');
        }

        if (strtoupper((string) $paidCurrency) !== strtoupper((string) $invoice->currency)) {
            throw new \Exception('Payment currency does not match the invoice currency.');
        }
    }

    /**
     * Resolve the Organization-owned subscription a verified payment activates.
     *
     * Every invoice belongs to a subscription (checkout creates it as
     * `past_due`; renewals/add-ons reference the existing one), so this simply
     * returns that row. markAsPaid() then activates it when it is trialing or
     * past_due — this is how a paid plan (including an expired trial) is
     * activated by verified payment only.
     */
    private function resolveSubscriptionForActivation(Invoice $invoice): Subscription
    {
        if (!$invoice->subscription) {
            throw new \Exception('Invoice is not linked to an Organization-owned subscription.');
        }

        return $invoice->subscription;
    }

    /**
     * Handle webhook callback for subscription payments.
     *
     * @param array $payload
     * @param string $signature
     * @return array
     */
    public function handleSubscriptionWebhook(array $payload, string $signature): array
    {
        $webhookData = $this->provider->handleWebhook($payload, $signature);

        $event = $webhookData['event'];
        $reference = $webhookData['reference'];

        // Only process successful payment events
        if (!in_array($event, ['charge.completed', 'transaction.successful'])) {
            return [
                'success' => true,
                'status' => 'ignored',
                'message' => 'Event not processed: ' . $event,
            ];
        }

        if ($webhookData['status'] !== 'successful' && $webhookData['status'] !== 'completed') {
            $invoice = Invoice::where('metadata->payment_reference', $reference)->first();
            if ($invoice && $invoice->subscription) {
                event(new \App\Events\SubscriptionPaymentFailed(
                    $invoice->subscription->representativeProviderId(),
                    $invoice->subscription->id,
                    $invoice->id
                ));
            }

            return [
                'success' => true,
                'status' => 'ignored',
                'message' => 'Payment not successful: ' . $webhookData['status'],
            ];
        }

        return $this->verifySubscriptionPayment($reference);
    }

    /**
     * Refund a subscription payment.
     *
     * @param string $invoiceId
     * @param float|null $amount
     * @return array
     */
    public function refundSubscriptionPayment(string $invoiceId, ?float $amount = null): array
    {
        $invoice = Invoice::findOrFail($invoiceId);

        if ($invoice->status !== 'paid') {
            throw new \Exception('Invoice is not paid');
        }

        $paymentReference = $invoice->metadata['payment_reference'] ?? null;

        if (!$paymentReference) {
            throw new \Exception('No payment reference found on invoice');
        }

        $refundResult = $this->provider->refundPayment($paymentReference, $amount);

        if ($refundResult['success']) {
            // Update invoice status to refunded
            $invoice->update([
                'status' => 'refunded',
                'metadata' => array_merge($invoice->metadata ?? [], [
                    'refund_reference' => $refundResult['reference'],
                    'refunded_at' => now()->toIso8601String(),
                    'refund_amount' => $refundResult['amount_refunded'],
                ]),
            ]);
        }

        return $refundResult;
    }
}
