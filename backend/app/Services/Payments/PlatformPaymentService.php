<?php

namespace App\Services\Payments;

use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentReference;
use App\Models\Subscription;
use App\Services\CapabilityResolver;
use App\Services\InvoiceService;
use App\Services\ManualDepositReferenceService;
use App\Services\OrganizationBillingCheckoutService;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\PlanService;
use App\Services\SubscriptionNotificationService;
use App\Services\SubscriptionService;
use App\Support\TenantBootstrap;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * PlatformPaymentService — Gateway orchestration & server-authoritative
 * verification for Organization subscription payments (Flutterwave v4).
 *
 * Shares the exact Organization `Invoice` model, `SubscriptionService`
 * transition rules, `PlatformPaymentReference` uniqueness registry, audit log,
 * capability cache invalidation, and committed notifications with Manual Deposits.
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

    public function isFlutterwaveAvailable(): bool
    {
        if (method_exists($this->provider, 'isConfigured')) {
            return (bool) $this->provider->isConfigured();
        }

        // Mocked PaymentProviderInterface implementations in automated tests remain callable.
        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getGatewayChannels(string $currency = 'UGX'): array
    {
        if (!$this->isFlutterwaveAvailable()) {
            return [];
        }

        if (method_exists($this->provider, 'getSupportedChannels')) {
            return $this->provider->getSupportedChannels($currency);
        }

        return [];
    }

    /**
     * Start or resume a server-authoritative Flutterwave checkout for any valid
     * Organization lifecycle scenario (initial paid, trial conversion, prorated
     * upgrade, cycle change, renewal, scheduled-downgrade renewal, reactivation).
     */
    public function startSubscriptionCheckout(
        Organization $organization,
        string $planId,
        string $billingCycle,
        string $customerEmail,
        ?string $customerName = null,
        ?string $customerPhone = null,
        ?string $intent = null,
        ?string $gatewayChannel = null
    ): array {
        if (!$this->isFlutterwaveAvailable()) {
            throw ValidationException::withMessages([
                'payment_method' => ['Flutterwave online checkout is not configured yet. Please complete payment using Manual Deposit.'],
            ]);
        }

        $orgCheckout = app(OrganizationBillingCheckoutService::class);
        [$invoice] = $orgCheckout->resolveOrCreateGatewayInvoice(
            $organization,
            $planId,
            $billingCycle,
            $intent
        );

        $plan = $this->planService->getPlanById($planId);
        $redirectUrl = config('services.flutterwave.redirect_url') ?: (config('app.url') . '/billing/payment/callback');

        return DB::transaction(function () use (
            $organization,
            $invoice,
            $plan,
            $billingCycle,
            $customerEmail,
            $customerName,
            $customerPhone,
            $gatewayChannel,
            $redirectUrl
        ) {
            $result = $this->initializeInvoicePayment(
                $invoice,
                $customerEmail,
                $customerName,
                $customerPhone,
                [
                    'organization_id' => $organization->id,
                    'plan_id'         => $plan?->id,
                    'gateway_channel' => $gatewayChannel,
                ],
                $redirectUrl,
                $gatewayChannel
            );

            return [
                'success'            => true,
                'plan'               => [
                    'id'   => $plan?->id,
                    'name' => $plan?->name,
                    'slug' => $plan?->slug,
                ],
                'billing_cycle'      => $billingCycle,
                'amount'             => (float) $invoice->total,
                'currency'           => $invoice->currency,
                'subscription_id'    => $invoice->subscription_id,
                'invoice_id'         => $invoice->id,
                'invoice_number'     => $invoice->invoice_number,
                'payment_id'         => $result['payment_id'] ?? null,
                'payment_link'       => $result['payment_link'],
                'reference'          => $result['reference'],
                'provider_reference' => $result['provider_reference'],
            ];
        });
    }

    /**
     * Describe the Organization's resumable unpaid checkout, if any.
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
            'payment_link'    => $invoice->metadata['payment_link'] ?? null,
        ];
    }

    /**
     * Initialize Flutterwave payment for an existing eligible Organization invoice
     * (reused across Resume / Channel Switch without generating duplicate invoices).
     */
    public function initializeSubscriptionPayment(
        string $invoiceId,
        string $customerEmail,
        string $customerName,
        ?string $customerPhone = null,
        ?string $gatewayChannel = null
    ): array {
        if (!$this->isFlutterwaveAvailable()) {
            throw ValidationException::withMessages([
                'payment_method' => ['Flutterwave online checkout is not configured yet. Please complete payment using Manual Deposit.'],
            ]);
        }

        // Flutterwave rejects localhost/HTTP redirects, so the resume/channel-switch
        // path must honour the same configured tunnel as startSubscriptionCheckout().
        $redirectUrl = config('services.flutterwave.redirect_url') ?: (config('app.url') . '/billing/payment/callback');

        return DB::transaction(function () use ($invoiceId, $customerEmail, $customerName, $customerPhone, $gatewayChannel, $redirectUrl) {
            $invoice = Invoice::whereKey($invoiceId)->lockForUpdate()->firstOrFail();

            return $this->initializeInvoicePayment(
                $invoice,
                $customerEmail,
                $customerName,
                $customerPhone,
                [
                    'organization_id' => $this->resolveInvoiceOrganizationId($invoice),
                    'gateway_channel' => $gatewayChannel,
                ],
                $redirectUrl,
                $gatewayChannel
            );
        });
    }

    private function initializeInvoicePayment(
        Invoice $invoice,
        string $customerEmail,
        ?string $customerName,
        ?string $customerPhone,
        array $metadata = [],
        ?string $redirectUrl = null,
        ?string $gatewayChannel = null
    ): array {
        if ($invoice->status === Invoice::STATUS_PAID) {
            throw new ConflictHttpException('Invoice is already paid.');
        }

        if (in_array($invoice->status, [Invoice::STATUS_CANCELLED, Invoice::STATUS_EXPIRED], true)) {
            throw ValidationException::withMessages([
                'invoice_id' => ['This invoice is no longer active. Please start a fresh checkout.'],
            ]);
        }

        $hasPendingManual = InvoicePayment::where('invoice_id', $invoice->id)
            ->where('status', InvoicePayment::STATUS_PENDING_VERIFICATION)
            ->exists();

        if ($hasPendingManual || $invoice->status === Invoice::STATUS_PENDING_VERIFICATION) {
            throw new ConflictHttpException(
                'A manual deposit submission for this invoice is already awaiting administrator verification.'
            );
        }

        $reference = 'SUB-' . strtoupper(Str::random(12));
        $idempotencyKey = 'flw_org_' . substr(str_replace('-', '', $invoice->id), 0, 12) . '_' . substr(md5($reference), 0, 12);
        $network = match ($gatewayChannel) {
            'mtn_momo'     => 'MTN',
            'airtel_money' => 'AIRTEL',
            default        => null,
        };
        $channelLabel = match ($gatewayChannel) {
            'mtn_momo'     => 'Flutterwave (MTN MoMo)',
            'airtel_money' => 'Flutterwave (Airtel Money)',
            default        => 'Flutterwave Checkout',
        };

        $result = $this->provider->initializePayment([
            'reference'       => $reference,
            'idempotency_key' => $idempotencyKey,
            'amount'          => (float) $invoice->total,
            'currency'        => $invoice->currency,
            'email'           => $customerEmail,
            'customer_name'   => $customerName,
            'phone'           => $customerPhone,
            'network'         => $network,
            'title'           => 'Tybuel Subscription Payment',
            'description'     => "Payment for invoice {$invoice->invoice_number}",
            'metadata'        => array_merge([
                'invoice_id'      => $invoice->id,
                'invoice_number'  => $invoice->invoice_number,
                'subscription_id' => $invoice->subscription_id,
                'type'            => 'subscription_payment',
            ], $metadata),
            'redirect_url'    => $redirectUrl ?: config('app.url') . '/billing/payment/callback',
        ]);

        $gatewayChargeId = $result['provider_reference'] ?? $result['reference'] ?? $reference;

        // Persist awaiting gateway attempt so admin queue & customer billing history see it clearly.
        $payment = InvoicePayment::create([
            'invoice_id'                   => $invoice->id,
            'platform_payment_method_id'   => null,
            'status'                       => 'pending',
            'currency'                     => $invoice->currency,
            'amount'                       => $invoice->total,
            'payment_method'               => $gatewayChannel ?: 'mobile_money',
            'payment_gateway'              => $this->provider->getProviderName(),
            'payment_method_name_snapshot' => $channelLabel,
            'method_category_snapshot'     => $gatewayChannel ?: 'flutterwave',
            'payer_name'                   => $customerName ?: $customerEmail,
            'payer_contact'                => $customerPhone ?: $customerEmail,
            'transaction_id'               => $reference,
            'external_reference'           => (string) $gatewayChargeId,
            'submitted_at'                 => Carbon::now(),
            'metadata'                     => [
                'payment_reference'  => $reference,
                'provider_reference' => $gatewayChargeId,
                'gateway_channel'    => $gatewayChannel,
                'idempotency_key'    => $idempotencyKey,
                'purchase_intent'    => $invoice->billing_purpose ?? ($invoice->metadata['billing_purpose'] ?? null),
            ],
        ]);

        $invoice->update([
            'payment_method' => $gatewayChannel ?: 'flutterwave',
            'metadata'       => array_merge($invoice->metadata ?? [], [
                'payment_reference'  => $result['reference'],
                'provider_reference' => $gatewayChargeId,
                'payment_provider'   => $this->provider->getProviderName(),
                'payment_link'       => $result['payment_link'] ?? null,
            ]),
        ]);

        $this->recordAuditLog(
            PlatformPaymentAuditLog::ACTION_GATEWAY_INITIALIZED,
            $invoice->id,
            $payment->id,
            [
                'reference'          => $reference,
                'provider_reference' => $gatewayChargeId,
                'amount'             => (float) $invoice->total,
                'currency'           => $invoice->currency,
                'channel'            => $gatewayChannel,
            ]
        );

        $result['payment_id'] = $payment->id;

        return $result;
    }

    /**
     * Authoritative server-side verification and shared commercial activation.
     *
     * Never trusts client redirects/statuses/amounts; verifies directly with the
     * gateway, isolates cross-Organization and cross-domain access, enforces
     * shared reference uniqueness & stale protection, and triggers the same
     * committed SubscriptionService transitions as Manual Deposits.
     */
    public function verifySubscriptionPayment(string $reference, ?string $expectedOrganizationId = null): array
    {
        $verificationResult = $this->provider->verifyPayment($reference);
        $gwStatus = strtolower((string) ($verificationResult['status'] ?? 'failed'));
        $gwChargeId = (string) ($verificationResult['provider_reference'] ?? $reference);
        $gwRef = (string) ($verificationResult['reference'] ?? $reference);

        if (isset($verificationResult['environment']) && $verificationResult['environment'] !== 'sandbox') {
            throw new \Exception('Only Flutterwave Sandbox verification is permitted in this phase.');
        }

        // Pre-tenant discovery via privileged connection (strictly to locate owning Org).
        $adminConn = TenantBootstrap::connectionName();
        $invoiceStub = $this->locateSubscriptionInvoice($adminConn, $reference, $gwRef, $gwChargeId);

        if (!$invoiceStub) {
            throw new \Exception('Invoice not found for this payment reference');
        }

        $invoiceOrganizationId = $this->resolveInvoiceOrganizationId($invoiceStub);
        if ($expectedOrganizationId !== null && $invoiceOrganizationId !== $expectedOrganizationId) {
            throw new AccessDeniedHttpException('This payment does not belong to your organisation.');
        }

        $txResult = DB::transaction(function () use (
            $verificationResult,
            $reference,
            $gwStatus,
            $gwChargeId,
            $gwRef,
            $invoiceStub,
            $invoiceOrganizationId
        ) {
            $this->scopeOrganizationContext($invoiceOrganizationId);

            $invoice = Invoice::with('subscription')->whereKey($invoiceStub->id)->lockForUpdate()->firstOrFail();

            // Locate matching gateway InvoicePayment row cleanly
            $payment = InvoicePayment::where('invoice_id', $invoice->id)
                ->where('payment_gateway', $this->provider->getProviderName())
                ->where(function ($q) use ($reference, $gwRef, $gwChargeId) {
                    $q->where('transaction_id', $reference)
                        ->orWhere('external_reference', $reference)
                        ->orWhere('transaction_id', $gwRef)
                        ->orWhere('external_reference', $gwChargeId);
                })
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->first();

            // 1. Pending gateway status -> update attempt, NEVER activate.
            if ($gwStatus === 'pending') {
                if ($payment && !in_array($payment->status, ['completed', InvoicePayment::STATUS_VERIFIED], true)) {
                    $payment->update([
                        'status'           => 'pending',
                        'gateway_response' => $verificationResult['data'] ?? [],
                    ]);
                }

                return [
                    'success'         => false,
                    'status'          => 'pending',
                    'message'         => 'Payment is still pending confirmation with Flutterwave.',
                    'organization_id' => $invoiceOrganizationId,
                ];
            }

            // 2. Failed / cancelled / expired gateway status -> record failure, preserve subscription & invoice.
            if (!($verificationResult['success'] ?? false) || !FlutterwaveProvider::isSuccessfulStatus($gwStatus)) {
                $mappedStatus = $gwStatus === 'cancelled' ? 'cancelled' : 'failed';
                if ($payment && !in_array($payment->status, ['completed', InvoicePayment::STATUS_VERIFIED], true)) {
                    $payment->update([
                        'status'           => $mappedStatus,
                        'processed_at'     => Carbon::now(),
                        'gateway_response' => $verificationResult['data'] ?? [],
                    ]);
                }

                if ($invoice->subscription_id) {
                    $this->subscriptionService->recordBillingEvent(
                        $invoice->subscription_id,
                        'gateway_payment_failed',
                        'Flutterwave payment did not succeed (' . $gwStatus . ')',
                        [
                            'invoice_id'         => $invoice->id,
                            'payment_id'         => $payment?->id,
                            'provider_reference' => $gwChargeId,
                            'gateway_status'     => $gwStatus,
                        ]
                    );
                }

                $this->recordAuditLog(
                    PlatformPaymentAuditLog::ACTION_GATEWAY_FAILED,
                    $invoice->id,
                    $payment?->id,
                    [
                        'reference'          => $reference,
                        'provider_reference' => $gwChargeId,
                        'gateway_status'     => $gwStatus,
                    ]
                );

                return [
                    'success'         => false,
                    'status'          => $gwStatus ?: 'failed',
                    'message'         => 'Payment verification failed',
                    'organization_id' => $invoiceOrganizationId,
                ];
            }

            // 3. Authoritative identity & invoice-association assertions (when already paid OR before paying).
            //
            // The per-attempt payment row (written atomically at initialisation)
            // is the authoritative source of THIS attempt's references; the
            // invoice metadata only records the most-recent attempt, so a later
            // re-initialisation must never invalidate an earlier successful
            // charge. Both sources are STORED associations — gateway-reported
            // identifiers alone are never trusted.
            $metaInvoiceId = $verificationResult['meta']['invoice_id'] ?? null;

            if ($metaInvoiceId !== null && (string) $metaInvoiceId !== (string) $invoice->id) {
                throw new \Exception('Gateway transaction invoice metadata does not match target invoice.');
            }

            $storedPayRefs = array_values(array_unique(array_filter(
                [$invoice->metadata['payment_reference'] ?? null, $payment?->transaction_id],
                fn ($v) => $v !== null && $v !== ''
            )));
            $storedChargeRefs = array_values(array_unique(array_filter(
                [$invoice->metadata['provider_reference'] ?? null, $payment?->external_reference],
                fn ($v) => $v !== null && $v !== ''
            )));

            if (str_starts_with($gwRef, 'SUB-') && $storedPayRefs !== [] && !in_array($gwRef, $storedPayRefs, true)) {
                throw new \Exception('Gateway transaction reference does not match expected invoice reference.');
            }
            if (str_starts_with($gwChargeId, 'chg_') && $storedChargeRefs !== [] && !in_array($gwChargeId, $storedChargeRefs, true)) {
                throw new \Exception('Gateway charge identifier mismatch.');
            }

            // 4. Duplicate / already-settled guard (idempotent replay vs cross-channel double settlement)
            if ($invoice->status === Invoice::STATUS_PAID) {
                $settledBySameGateway = InvoicePayment::where('invoice_id', $invoice->id)
                    ->whereIn('status', ['completed', InvoicePayment::STATUS_VERIFIED])
                    ->where('payment_gateway', $this->provider->getProviderName())
                    ->where(function ($q) use ($reference, $gwChargeId, $gwRef) {
                        $q->where('transaction_id', $reference)
                            ->orWhere('transaction_id', $gwChargeId)
                            ->orWhere('transaction_id', $gwRef)
                            ->orWhere('external_reference', $reference)
                            ->orWhere('external_reference', $gwChargeId);
                    })
                    ->exists();

                if ($settledBySameGateway) {
                    return [
                        'success'         => true,
                        'status'          => 'already_paid',
                        'message'         => 'Invoice already paid',
                        'invoice'         => $invoice,
                        'organization_id' => $invoiceOrganizationId,
                    ];
                }

                throw new ConflictHttpException('This invoice has already been settled by another payment.');
            }

            if ($invoice->status === Invoice::STATUS_CANCELLED) {
                throw new ConflictHttpException('Cancelled invoices cannot be verified.');
            }

            // 5. Exact amount and currency checks before touching settlement state.
            $this->assertPaymentMatchesInvoice($verificationResult, $invoice);

            $now = Carbon::now();
            $methodType = (string) ($verificationResult['payment_method'] ?? 'mobile_money');
            $claimRef = $gwChargeId !== '' ? $gwChargeId : $reference;

            if (!$payment) {
                $payment = InvoicePayment::create([
                    'invoice_id'                   => $invoice->id,
                    'platform_payment_method_id'   => null,
                    'status'                       => 'pending',
                    'currency'                     => $invoice->currency,
                    'amount'                       => $invoice->total,
                    'payment_method'               => $methodType,
                    'payment_gateway'              => $this->provider->getProviderName(),
                    'payment_method_name_snapshot' => 'Flutterwave Checkout',
                    'method_category_snapshot'     => 'flutterwave',
                    'transaction_id'               => $reference,
                    'external_reference'           => $claimRef,
                    'submitted_at'                 => $now,
                    'metadata'                     => [
                        'payment_reference'  => $reference,
                        'provider_reference' => $gwChargeId,
                    ],
                ]);
            }

            // 6. Claim gateway-namespaced settlement in shared cross-domain registry.
            app(ManualDepositReferenceService::class)->markGatewaySettled(
                $this->provider->getProviderName(),
                PlatformPaymentReference::DOMAIN_ORGANIZATION,
                $invoice->id,
                $payment->id,
                $claimRef
            );

            // 7. Resolve purchase parameters & evaluate shared stale-purchase protection.
            $subscription = $this->resolveSubscriptionForActivation($invoice);
            $organization = $invoiceOrganizationId ? Organization::whereKey($invoiceOrganizationId)->lockForUpdate()->first() : null;
            $liveSub = $organization
                ? Subscription::where('organization_id', $organization->id)->live()->lockForUpdate()->first()
                : null;

            $meta = $invoice->metadata ?? [];
            $kind = $meta['kind'] ?? null;
            $purpose = $invoice->billing_purpose ?? ($meta['billing_purpose'] ?? $kind ?? 'initial_paid');
            $targetPlanId = $meta['target_plan_id'] ?? $meta['plan_id'] ?? $subscription->plan_id;
            $targetCycle = (string) ($meta['billing_cycle'] ?? $subscription->billing_cycle ?? 'monthly');
            $isProrated = (bool) ($meta['prorated'] ?? false);
            $targetPlan = $targetPlanId ? Plan::find($targetPlanId) : null;

            $staleReason = $this->detectOrganizationStaleReason($subscription, $liveSub, $targetPlan, $purpose, $meta, $isProrated);

            if ($staleReason !== null) {
                $payment->update([
                    'status'            => 'completed',
                    'payment_method'    => $methodType,
                    'transaction_id'    => $gwChargeId,
                    'external_reference'=> $reference,
                    'verified_amount'   => $invoice->total,
                    'verified_at'       => $now,
                    'processed_at'      => $now,
                    'gateway_response'  => $verificationResult['data'] ?? [],
                    'resolution_status' => 'requires_manual_resolution',
                    'resolution_reason' => $staleReason,
                    'metadata'          => array_merge($payment->metadata ?? [], [
                        'gateway_verified'   => true,
                        'provider_reference' => $gwChargeId,
                    ]),
                ]);

                $invoice->update([
                    'status'         => Invoice::STATUS_PAID,
                    'paid_at'        => $now,
                    'payment_method' => $methodType,
                    'metadata'       => array_merge($meta, [
                        'resolution_status' => 'requires_manual_resolution',
                        'resolution_reason' => $staleReason,
                    ]),
                ]);

                $this->recordAuditLog(
                    PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_REQ,
                    $invoice->id,
                    $payment->id,
                    [
                        'reason'             => $staleReason,
                        'provider_reference' => $gwChargeId,
                        'gateway'            => $this->provider->getProviderName(),
                    ]
                );

                if ($invoiceOrganizationId) {
                    app(SubscriptionNotificationService::class)->notifyPaymentRequiresManualResolution(
                        PlatformPaymentReference::DOMAIN_ORGANIZATION,
                        (string) $invoiceOrganizationId,
                        $payment->id,
                        $invoice->invoice_number,
                        $staleReason
                    );
                }

                return [
                    'success'                    => true,
                    'status'                     => 'requires_manual_resolution',
                    'requires_manual_resolution' => true,
                    'resolution_reason'          => $staleReason,
                    'message'                    => 'Funds verified by gateway, but manual administrative resolution is required because subscription state changed.',
                    'invoice'                    => $invoice->fresh(),
                    'subscription'               => $liveSub ?? $subscription,
                    'verification_data'          => $verificationResult,
                    'organization_id'            => $invoiceOrganizationId,
                ];
            }

            // 8. Atomic settlement + shared commercial subscription transition.
            $payment->update([
                'status'             => 'completed',
                'payment_method'     => $methodType,
                'transaction_id'     => $gwChargeId,
                'external_reference' => $reference,
                'verified_amount'    => $invoice->total,
                'verified_at'        => $now,
                'processed_at'       => $now,
                'gateway_response'   => $verificationResult['data'] ?? [],
                'metadata'           => array_merge($payment->metadata ?? [], [
                    'gateway_verified'   => true,
                    'provider_reference' => $gwChargeId,
                ]),
            ]);

            $invoice->update([
                'status'         => Invoice::STATUS_PAID,
                'paid_at'        => $now,
                'payment_method' => $methodType,
            ]);

            if ($kind === 'plan_upgrade' || in_array($purpose, ['trial_conversion', 'upgrade', 'cycle_change'], true)) {
                $activatedSub = $this->subscriptionService->applyPaidUpgrade(
                    $subscription->id,
                    (string) $targetPlanId,
                    $targetCycle
                );
            } elseif ($kind === 'renewal' || $purpose === 'renewal') {
                $activatedSub = $this->subscriptionService->applyPaidRenewal(
                    $subscription->id,
                    $targetCycle,
                    $targetPlanId ? (string) $targetPlanId : null
                );
            } else {
                $activatedSub = $this->subscriptionService->activateSubscription($subscription->id);
            }

            $this->recordAuditLog(
                PlatformPaymentAuditLog::ACTION_GATEWAY_VERIFIED,
                $invoice->id,
                $payment->id,
                [
                    'gateway'            => $this->provider->getProviderName(),
                    'provider_reference' => $gwChargeId,
                    'payment_reference'  => $reference,
                    'verified_amount'    => (float) $invoice->total,
                    'currency'           => $invoice->currency,
                ]
            );
            $this->recordAuditLog(
                PlatformPaymentAuditLog::ACTION_INVOICE_SETTLED,
                $invoice->id,
                $payment->id,
                [
                    'invoice_number' => $invoice->invoice_number,
                    'total'          => (float) $invoice->total,
                    'gateway'        => $this->provider->getProviderName(),
                ]
            );
            $this->recordAuditLog(
                PlatformPaymentAuditLog::ACTION_SUBSCRIPTION_ACTIVATED,
                $invoice->id,
                $payment->id,
                [
                    'plan_id'       => $activatedSub->plan_id,
                    'billing_cycle' => $activatedSub->billing_cycle,
                    'status'        => $activatedSub->status,
                    'gateway'       => $this->provider->getProviderName(),
                ]
            );

            if ($invoiceOrganizationId) {
                $downgradeApplied = (bool) ($meta['scheduled_downgrade_applied'] ?? false)
                    || (($kind === 'renewal' || $purpose === 'renewal') && $targetPlan && $subscription->plan_id !== $targetPlan->id);

                app(SubscriptionNotificationService::class)->notifyPaymentVerifiedAndActivated(
                    PlatformPaymentReference::DOMAIN_ORGANIZATION,
                    (string) $invoiceOrganizationId,
                    $payment->id,
                    $invoice->id,
                    $invoice->invoice_number,
                    $targetPlan?->name ?? $activatedSub->plan?->name ?? 'Subscription',
                    $targetCycle,
                    $downgradeApplied
                );
            }

            return [
                'success'                    => true,
                'status'                     => 'completed',
                'requires_manual_resolution' => false,
                'invoice'                    => $invoice->fresh(),
                'subscription'               => $activatedSub,
                'verification_data'          => $verificationResult,
                'organization_id'            => $invoiceOrganizationId,
            ];
        });

        if (!empty($txResult['organization_id'])) {
            app(CapabilityResolver::class)->clearOrganizationCache((string) $txResult['organization_id']);
        }

        if (($txResult['status'] ?? null) === 'completed' && !empty($txResult['subscription'])) {
            $activated = $txResult['subscription'];

            // The SubscriptionRenewed event is provider-scoped (its listener writes a
            // provider-keyed notification). An Organization-owned subscription can have
            // no representative Provider, so only dispatch when one actually exists.
            // Organization-domain settlement notifications are handled separately by
            // SubscriptionNotificationService::notifyPaymentVerifiedAndActivated().
            $representativeProviderId = $activated->representativeProviderId();

            if ($representativeProviderId !== null) {
                event(new \App\Events\SubscriptionRenewed(
                    $representativeProviderId,
                    $activated->id,
                    $txResult['invoice']->id
                ));
            }
        }

        unset($txResult['organization_id']);

        return $txResult;
    }

    /**
     * Handle webhook callback for subscription payments.
     */
    public function handleSubscriptionWebhook(array $payload, string $signature): array
    {
        $webhookData = $this->provider->handleWebhook($payload, $signature);

        $event = (string) ($webhookData['event'] ?? '');
        $data = $webhookData['data'] ?? [];
        $reference = (string) ($webhookData['reference'] ?? ($data['id'] ?? $data['reference'] ?? ''));
        $status = strtolower((string) ($webhookData['status'] ?? 'failed'));

        if ($reference === '') {
            return [
                'success' => false,
                'status'  => 'ignored',
                'message' => 'Missing gateway transaction reference',
            ];
        }

        $failedEvents = ['charge.failed', 'transaction.failed', 'charge.cancelled', 'charge.expired'];
        if (in_array($event, $failedEvents, true) || in_array($status, ['failed', 'cancelled', 'expired'], true)) {
            $this->recordWebhookFailure($reference, $status ?: 'failed');

            return [
                'success' => true,
                'status'  => 'ignored',
                'message' => 'Payment not successful: ' . ($status ?: $event),
            ];
        }

        if (!in_array($event, ['charge.completed', 'transaction.successful', 'charge.succeeded'], true)) {
            return [
                'success' => true,
                'status'  => 'ignored',
                'message' => 'Event not processed: ' . $event,
            ];
        }

        if (!FlutterwaveProvider::isSuccessfulStatus($status)) {
            return [
                'success' => true,
                'status'  => 'ignored',
                'message' => 'Payment not successful: ' . $status,
            ];
        }

        return $this->verifySubscriptionPayment($reference);
    }

    private function recordWebhookFailure(string $reference, string $status): void
    {
        $adminConn = TenantBootstrap::connectionName();
        $invoiceStub = $this->locateSubscriptionInvoice($adminConn, $reference, $reference, $reference);
        if (!$invoiceStub) {
            return;
        }

        $orgId = $this->resolveInvoiceOrganizationId($invoiceStub);
        DB::transaction(function () use ($invoiceStub, $orgId, $reference, $status): void {
            $this->scopeOrganizationContext($orgId);
            $payment = InvoicePayment::where('invoice_id', $invoiceStub->id)
                ->where('payment_gateway', $this->provider->getProviderName())
                ->where(function ($q) use ($reference) {
                    $q->where('transaction_id', $reference)->orWhere('external_reference', $reference);
                })
                ->whereNotIn('status', ['completed', InvoicePayment::STATUS_VERIFIED])
                ->lockForUpdate()
                ->first();

            if ($payment) {
                $payment->update([
                    'status'       => $status === 'cancelled' ? 'cancelled' : 'failed',
                    'processed_at' => Carbon::now(),
                ]);
            }

            if ($invoiceStub->subscription_id) {
                $this->subscriptionService->recordBillingEvent(
                    $invoiceStub->subscription_id,
                    'gateway_payment_failed',
                    'Gateway webhook reported payment failure (' . $status . ')',
                    [
                        'invoice_id' => $invoiceStub->id,
                        'reference'  => $reference,
                        'status'     => $status,
                    ]
                );
            }
        });
    }

    private function locateSubscriptionInvoice(string $conn, string $lookup, string $gwRef, string $gwChargeId): ?Invoice
    {
        $candidates = array_values(array_unique(array_filter([$lookup, $gwRef, $gwChargeId], fn ($v) => $v !== '')));

        $invoice = Invoice::on($conn)
            ->where(function ($q) use ($candidates) {
                foreach ($candidates as $c) {
                    $q->orWhere('metadata->payment_reference', $c)
                        ->orWhere('metadata->provider_reference', $c);
                }
            })
            ->orderByDesc('created_at')
            ->first();

        if ($invoice) {
            return $invoice;
        }

        $payment = InvoicePayment::on($conn)
            ->where('payment_gateway', $this->provider->getProviderName())
            ->where(function ($q) use ($candidates) {
                $q->whereIn('transaction_id', $candidates)
                    ->orWhereIn('external_reference', $candidates);
            })
            ->orderByDesc('created_at')
            ->first();

        return $payment ? Invoice::on($conn)->find($payment->invoice_id) : null;
    }

    private function detectOrganizationStaleReason(
        ?Subscription $invoiceSub,
        ?Subscription $liveSub,
        ?Plan $targetPlan,
        string $purpose,
        array $meta,
        bool $isProrated
    ): ?string {
        if (!$targetPlan || !$targetPlan->is_active || $targetPlan->provider_type === 'specialist') {
            return 'Requested Organization plan is unavailable or inactive.';
        }

        if ($isProrated) {
            $stillActiveSamePlan = $invoiceSub
                && $invoiceSub->status === 'active'
                && ($invoiceSub->ends_at === null || $invoiceSub->ends_at->isFuture())
                && (!isset($meta['current_plan_id']) || $invoiceSub->plan_id === $meta['current_plan_id']);

            if (!$stillActiveSamePlan) {
                return 'Prorated upgrade calculation became stale because the underlying subscription expired or switched plans before verification.';
            }
        }

        if ($invoiceSub && $invoiceSub->status === Subscription::STATUS_PENDING_PAYMENT && $liveSub && $liveSub->id !== $invoiceSub->id) {
            return 'Another live subscription became active for this organisation while this payment was pending.';
        }

        if ($purpose === 'renewal' && (!$invoiceSub || $invoiceSub->status !== 'active')) {
            return 'Organization subscription is no longer active for a renewal extension.';
        }

        return null;
    }

    private function recordAuditLog(string $action, string $invoiceId, string|null $paymentId, array $metadata): void
    {
        PlatformPaymentAuditLog::on(TenantBootstrap::connectionName())->create([
            'actor_user_id'  => null,
            'action'         => $action,
            'billing_domain' => 'organization',
            'subject_type'   => $paymentId ? 'invoice_payment' : 'invoice',
            'subject_id'     => $paymentId ?: $invoiceId,
            'invoice_id'     => $invoiceId,
            'payment_id'     => $paymentId,
            'metadata'       => $metadata,
        ]);
    }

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

    private function currentOrganizationContext(): string
    {
        try {
            $row = DB::selectOne("SELECT current_setting('app.current_organization_id', true) AS org_id");

            return (string) ($row->org_id ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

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

    private function resolveSubscriptionForActivation(Invoice $invoice): Subscription
    {
        if (!$invoice->subscription) {
            throw new \Exception('Invoice is not linked to an Organization-owned subscription.');
        }

        return $invoice->subscription;
    }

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
            $invoice->update([
                'status'   => 'refunded',
                'metadata' => array_merge($invoice->metadata ?? [], [
                    'refund_reference' => $refundResult['reference'],
                    'refunded_at'      => now()->toIso8601String(),
                    'refund_amount'    => $refundResult['amount_refunded'],
                ]),
            ]);
        }

        return $refundResult;
    }
}
