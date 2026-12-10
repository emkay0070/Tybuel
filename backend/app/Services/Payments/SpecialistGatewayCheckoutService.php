<?php

namespace App\Services\Payments;

use App\Models\Plan;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentReference;
use App\Models\Specialist;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
use App\Services\ManualDepositReferenceService;
use App\Services\PlatformPaymentVerificationService;
use App\Services\SpecialistBillingService;
use App\Services\SpecialistCapabilityResolver;
use App\Services\SpecialistSubscriptionService;
use App\Services\SubscriptionNotificationService;
use App\Support\TenantBootstrap;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * SpecialistGatewayCheckoutService — FW-2.
 *
 * Flutterwave v4 gateway checkout for GLOBAL Independent Specialist
 * subscriptions (`specialist_invoices` / `specialist_invoice_payments`).
 *
 * Reuses the exact FW-1 shared infrastructure:
 *  - the shared `PaymentProviderInterface` (FlutterwaveProvider) adapter,
 *  - the shared `platform_payment_references` settlement registry
 *    (`ManualDepositReferenceService::markGatewaySettled`) which guarantees a
 *    single gateway transaction can settle only ONE invoice across BOTH
 *    billing domains,
 *  - `SpecialistSubscriptionService::activatePaidPlan` for activation,
 *  - `PlatformPaymentVerificationService::detectSpecialistStaleReason` for
 *    stale/incompatible purchase protection,
 *  - `SubscriptionNotificationService` + `SpecialistCapabilityResolver` for
 *    transaction-coupled notifications and capability-cache invalidation.
 *
 * It never duplicates the gateway adapter, the billing architecture, or the
 * settlement registry. Initialization NEVER activates paid access: only the
 * authoritative server-side verification path (user-triggered or webhook) can
 * settle + activate, atomically and idempotently.
 */
class SpecialistGatewayCheckoutService
{
    private const SUPPORTED_CHANNELS = ['mtn_momo', 'airtel_money'];

    public function __construct(
        private readonly PaymentProviderInterface $provider,
        private readonly SpecialistSubscriptionService $subscriptionService,
        private readonly SpecialistBillingService $billingService,
        private readonly ManualDepositReferenceService $referenceService,
    ) {}

    // ── Availability ──────────────────────────────────────────────────────────

    public function isAvailable(): bool
    {
        if (method_exists($this->provider, 'isConfigured')) {
            return (bool) $this->provider->isConfigured();
        }

        // Mocked PaymentProviderInterface implementations in automated tests
        // remain callable.
        return true;
    }

    // ── Initialization (never activates) ──────────────────────────────────────

    /**
     * Initialize a Flutterwave gateway charge for an existing, eligible,
     * open Specialist invoice (server-authoritative amount/currency/purpose/
     * ownership). Reused across channel switches and resume: the SAME invoice
     * is charged again with a fresh gateway reference — no duplicate open
     * invoice is ever created, and no unresolved attempt is discarded.
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     * @throws AccessDeniedHttpException
     */
    public function initializeCheckout(
        Specialist $specialist,
        string $invoiceId,
        string $gatewayChannel,
        ?string $customerPhone = null,
        ?string $customerName = null,
        ?string $customerEmail = null
    ): array {
        if (!$this->isAvailable()) {
            throw ValidationException::withMessages([
                'payment_method' => ['Flutterwave online checkout is not configured yet. Please complete payment using Manual Deposit.'],
            ]);
        }

        if (!in_array($gatewayChannel, self::SUPPORTED_CHANNELS, true)) {
            throw ValidationException::withMessages([
                'gateway_channel' => ['The selected gateway channel is not supported.'],
            ]);
        }

        $conn = DB::getDefaultConnection();

        return DB::connection($conn)->transaction(function () use (
            $specialist,
            $invoiceId,
            $gatewayChannel,
            $customerPhone,
            $customerName,
            $customerEmail,
            $conn
        ): array {
            $db = DB::connection($conn);
            $db->statement(
                "SELECT set_config('app.current_specialist_id', ?, true)",
                [$specialist->id]
            );

            // Serialize against invoice creation / manual submission for the
            // same Specialist (same advisory key the billing service uses).
            if ($db->getDriverName() === 'pgsql') {
                $db->statement(
                    "SELECT pg_advisory_xact_lock(hashtext('specialist_invoice:' || ?::text))",
                    [$specialist->id]
                );
            }

            $invoice = SpecialistInvoice::on($conn)
                ->where('id', $invoiceId)
                ->where('specialist_id', $specialist->id)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                throw new AccessDeniedHttpException('This invoice does not belong to your Specialist account.');
            }

            if ($invoice->status === SpecialistInvoice::STATUS_PAID) {
                throw new ConflictHttpException('Invoice is already paid.');
            }

            if (in_array($invoice->status, [
                SpecialistInvoice::STATUS_CANCELLED,
                SpecialistInvoice::STATUS_EXPIRED,
            ], true)) {
                throw ValidationException::withMessages([
                    'invoice_id' => ['This invoice is no longer active. Please start a fresh checkout.'],
                ]);
            }

            $hasPendingManual = SpecialistInvoicePayment::on($conn)
                ->where('specialist_invoice_id', $invoice->id)
                ->where('status', SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION)
                ->exists();

            if ($hasPendingManual || $invoice->status === SpecialistInvoice::STATUS_PENDING_VERIFICATION) {
                throw new ConflictHttpException(
                    'A manual deposit submission for this invoice is already awaiting administrator verification.'
                );
            }

            $plan = Plan::on($conn)->find($invoice->plan_id);
            $reference = 'SUB-' . strtoupper(Str::random(12));
            $idempotencyKey = 'flw_spec_' . substr(str_replace('-', '', $invoice->id), 0, 12) . '_' . substr(md5($reference), 0, 12);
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
                'email'           => $customerEmail ?: '',
                'customer_name'   => $customerName ?: '',
                'phone'           => $customerPhone,
                'network'         => $network,
                'title'           => 'Tybuel Specialist Subscription Payment',
                'description'     => "Payment for invoice {$invoice->invoice_number}",
                'metadata'        => [
                    'invoice_id'      => $invoice->id,
                    'invoice_number'  => $invoice->invoice_number,
                    'specialist_id'   => $specialist->id,
                    'plan_id'         => $invoice->plan_id,
                    'type'            => 'specialist_subscription_payment',
                    'gateway_channel' => $gatewayChannel,
                ],
                'redirect_url'    => $this->resolveGatewayRedirectUrl(),
            ]);

            $gatewayChargeId = (string) ($result['provider_reference'] ?? $result['reference'] ?? $reference);

            // Persist the awaiting gateway attempt so the admin review queue and
            // the Specialist billing history both see it clearly.
            $payment = SpecialistInvoicePayment::on($conn)->create([
                'specialist_invoice_id'        => $invoice->id,
                'specialist_id'                => $specialist->id,
                'platform_payment_method_id'   => null,
                'payment_gateway'              => $this->provider->getProviderName(),
                'status'                       => SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT,
                'expected_amount'              => $invoice->total,
                'currency'                     => $invoice->currency,
                'payment_method_name_snapshot' => $channelLabel,
                'method_category_snapshot'     => $gatewayChannel,
                'payer_name'                   => $customerName ?: ($customerEmail ?: null),
                'payer_contact'                => $customerPhone ?: ($customerEmail ?: null),
                'transaction_id'               => $reference,
                'external_reference'           => $gatewayChargeId,
                'payment_method'               => $gatewayChannel,
                'submitted_at'                 => Carbon::now(),
                'metadata'                     => [
                    'payment_reference'  => $reference,
                    'provider_reference' => $gatewayChargeId,
                    'gateway_channel'    => $gatewayChannel,
                    'idempotency_key'    => $idempotencyKey,
                    'purchase_intent'    => $invoice->billing_purpose,
                ],
            ]);

            $invoice->update([
                'metadata' => array_merge($invoice->metadata ?? [], [
                    'payment_reference'  => (string) ($result['reference'] ?? $reference),
                    'provider_reference' => $gatewayChargeId,
                    'payment_provider'   => $this->provider->getProviderName(),
                    'payment_link'       => $result['payment_link'] ?? null,
                    'gateway_channel'    => $gatewayChannel,
                ]),
            ]);

            $this->recordAuditLog(
                $conn,
                PlatformPaymentAuditLog::ACTION_GATEWAY_INITIALIZED,
                $invoice->id,
                $payment->id,
                [
                    'reference'          => $reference,
                    'provider_reference' => $gatewayChargeId,
                    'amount'             => (float) $invoice->total,
                    'currency'           => $invoice->currency,
                    'channel'            => $gatewayChannel,
                    'plan_id'            => $invoice->plan_id,
                ]
            );

            $invoice->load(['plan', 'payments']);

            return [
                'success'            => true,
                'plan'               => $invoice->plan ? [
                    'id'   => $invoice->plan->id,
                    'name' => $invoice->plan->name,
                    'slug' => $invoice->plan->slug,
                ] : null,
                'billing_cycle'      => $invoice->billing_cycle,
                'amount'             => (float) $invoice->total,
                'currency'           => $invoice->currency,
                'specialist_id'      => $specialist->id,
                'invoice_id'         => $invoice->id,
                'invoice_number'     => $invoice->invoice_number,
                'payment_id'         => $payment->id,
                'payment_link'       => $result['payment_link'] ?? null,
                'reference'          => $result['reference'] ?? $reference,
                'provider_reference' => $gatewayChargeId,
                'gateway_channel'    => $gatewayChannel,
                'invoice'            => $this->billingService->serializeInvoice($invoice),
            ];
        });
    }

    // ── Authoritative verification (the ONLY activation path) ────────────────

    /**
     * Authoritative server-side verification + shared commercial activation for
     * a Specialist gateway payment.
     *
     * Never trusts client redirects/statuses/amounts: verifies directly with
     * the gateway, asserts the expected transaction identity and exact
     * amount/currency against the stored invoice association, claims the shared
     * cross-domain settlement registry, then settles + activates atomically,
     * idempotently and concurrency-safe. Pending / failed / cancelled / expired
     * gateway states NEVER activate.
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     * @throws AccessDeniedHttpException
     */
    public function verifyPayment(string $reference, ?string $expectedSpecialistId = null): array
    {
        $verificationResult = $this->provider->verifyPayment($reference);
        $gwStatus = strtolower((string) ($verificationResult['status'] ?? 'failed'));
        $gwChargeId = (string) ($verificationResult['provider_reference'] ?? $reference);
        $gwRef = (string) ($verificationResult['reference'] ?? $reference);

        if (isset($verificationResult['environment']) && $verificationResult['environment'] !== 'sandbox') {
            throw new \Exception('Only Flutterwave Sandbox verification is permitted in this phase.');
        }

        // Pre-discovery via privileged connection (strictly to locate the
        // owning Specialist invoice from STORED associations only).
        $adminConn = TenantBootstrap::connectionName();
        $invoiceStub = $this->locateSpecialistInvoice($adminConn, $reference, $gwRef, $gwChargeId);

        if (!$invoiceStub) {
            throw new \Exception('Invoice not found for this payment reference');
        }

        if ($expectedSpecialistId !== null && $invoiceStub->specialist_id !== $expectedSpecialistId) {
            throw new AccessDeniedHttpException('This payment does not belong to your Specialist account.');
        }

        $conn = DB::getDefaultConnection();

        $txResult = DB::connection($conn)->transaction(function () use (
            $verificationResult,
            $reference,
            $gwStatus,
            $gwChargeId,
            $gwRef,
            $invoiceStub,
            $conn
        ) {
            $db = DB::connection($conn);

            // Trusted transaction-local context derived from the stored
            // authoritative association — never from the request.
            $db->statement(
                "SELECT set_config('app.current_specialist_id', ?, true)",
                [$invoiceStub->specialist_id]
            );

            $invoice = SpecialistInvoice::on($conn)
                ->whereKey($invoiceStub->id)
                ->lockForUpdate()
                ->firstOrFail();

            $specialist = Specialist::on($conn)
                ->whereKey($invoice->specialist_id)
                ->lockForUpdate()
                ->firstOrFail();

            $payment = SpecialistInvoicePayment::on($conn)
                ->where('specialist_invoice_id', $invoice->id)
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
                if ($payment && !in_array($payment->status, [
                    SpecialistInvoicePayment::STATUS_VERIFIED,
                ], true)) {
                    $payment->update([
                        'status'           => SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT,
                        'gateway_response' => $verificationResult['data'] ?? [],
                    ]);
                }

                return [
                    'success'      => false,
                    'status'       => 'pending',
                    'message'      => 'Payment is still pending confirmation with Flutterwave.',
                    'specialist_id'=> $specialist->id,
                ];
            }

            // 2. Failed / cancelled / expired gateway status -> record failure,
            //    preserve subscription & invoice (funds may still arrive).
            if (!($verificationResult['success'] ?? false) || !FlutterwaveProvider::isSuccessfulStatus($gwStatus)) {
                $mappedStatus = $gwStatus === 'cancelled'
                    ? SpecialistInvoicePayment::STATUS_CANCELLED
                    : SpecialistInvoicePayment::STATUS_FAILED;

                if ($payment && !in_array($payment->status, [
                    SpecialistInvoicePayment::STATUS_VERIFIED,
                ], true)) {
                    $payment->update([
                        'status'           => $mappedStatus,
                        'processed_at'     => Carbon::now(),
                        'gateway_response' => $verificationResult['data'] ?? [],
                    ]);
                }

                $this->recordAuditLog(
                    $conn,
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
                    'success'      => false,
                    'status'       => $gwStatus ?: 'failed',
                    'message'      => 'Payment verification failed',
                    'specialist_id'=> $specialist->id,
                ];
            }

            // 3. Authoritative identity & invoice-association assertions.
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

            // 4. Duplicate / already-settled guard (idempotent replay vs
            //    cross-channel double settlement).
            if ($invoice->status === SpecialistInvoice::STATUS_PAID) {
                $settledBySameGateway = SpecialistInvoicePayment::on($conn)
                    ->where('specialist_invoice_id', $invoice->id)
                    ->where('status', SpecialistInvoicePayment::STATUS_VERIFIED)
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
                        'success'      => true,
                        'status'       => 'already_paid',
                        'message'      => 'Invoice already paid',
                        'invoice_id'   => $invoice->id,
                        'specialist_id'=> $specialist->id,
                        'invoice'      => $this->billingService->serializeInvoice($invoice->fresh(['plan', 'payments'])),
                    ];
                }

                throw new ConflictHttpException('This invoice has already been settled by another payment.');
            }

            if ($invoice->status === SpecialistInvoice::STATUS_CANCELLED) {
                throw new ConflictHttpException('Cancelled invoices cannot be verified.');
            }

            // 5. Exact amount and currency checks before touching settlement
            //    state.
            $this->assertPaymentMatchesInvoice($verificationResult, $invoice);

            $now = Carbon::now();
            $methodType = (string) ($verificationResult['payment_method'] ?? 'mobile_money');
            $claimRef = $gwChargeId !== '' ? $gwChargeId : $reference;

            if (!$payment) {
                $payment = SpecialistInvoicePayment::on($conn)->create([
                    'specialist_invoice_id'        => $invoice->id,
                    'specialist_id'                => $specialist->id,
                    'platform_payment_method_id'   => null,
                    'payment_gateway'              => $this->provider->getProviderName(),
                    'status'                       => SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT,
                    'expected_amount'              => $invoice->total,
                    'currency'                     => $invoice->currency,
                    'payment_method_name_snapshot' => 'Flutterwave Checkout',
                    'method_category_snapshot'     => 'flutterwave',
                    'payer_name'                   => null,
                    'payer_contact'                => null,
                    'transaction_id'               => $reference,
                    'external_reference'           => $claimRef,
                    'submitted_at'                 => $now,
                    'metadata'                     => [
                        'payment_reference'  => $reference,
                        'provider_reference' => $gwChargeId,
                    ],
                ]);
            }

            // 6. Claim gateway-namespaced settlement in the shared cross-domain
            //    registry (one transaction -> one invoice, across BOTH domains).
            $this->referenceService->markGatewaySettled(
                $this->provider->getProviderName(),
                PlatformPaymentReference::DOMAIN_SPECIALIST,
                $invoice->id,
                $payment->id,
                $claimRef,
                $conn
            );

            // 7. Resolve purchase parameters & evaluate shared stale-purchase
            //    protection.
            $plan = Plan::on($conn)->find($invoice->plan_id);
            $meta = $invoice->metadata ?? [];
            $isProrated = (bool) ($meta['prorated'] ?? false);
            $liveSub = SpecialistSubscription::on($conn)
                ->with('plan')
                ->where('specialist_id', $specialist->id)
                ->canonical()
                ->lockForUpdate()
                ->first();

            $staleReason = app(PlatformPaymentVerificationService::class)
                ->detectSpecialistStaleReason($invoice, $liveSub, $plan, $isProrated);

            if ($staleReason !== null) {
                $payment->update([
                    'status'             => SpecialistInvoicePayment::STATUS_VERIFIED,
                    'verified_amount'    => $invoice->total,
                    'verified_at'        => $now,
                    'verified_by'        => null,
                    'verification_notes' => 'Flutterwave gateway verification (authoritative).',
                    'processed_at'       => $now,
                    'gateway_response'   => $verificationResult['data'] ?? [],
                    'resolution_status'  => PlatformPaymentVerificationService::RESOLUTION_REQUIRED,
                    'resolution_reason'  => $staleReason,
                    'metadata'           => array_merge($payment->metadata ?? [], [
                        'gateway_verified'   => true,
                        'provider_reference' => $gwChargeId,
                    ]),
                ]);

                $invoice->update([
                    'status'   => SpecialistInvoice::STATUS_PAID,
                    'paid_at'  => $now,
                    'metadata' => array_merge($meta, [
                        'resolution_status' => PlatformPaymentVerificationService::RESOLUTION_REQUIRED,
                        'resolution_reason' => $staleReason,
                    ]),
                ]);

                $this->recordAuditLog(
                    $conn,
                    PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_REQ,
                    $invoice->id,
                    $payment->id,
                    [
                        'reason'             => $staleReason,
                        'verified_amount'    => (float) $invoice->total,
                        'provider_reference' => $gwChargeId,
                        'gateway'            => $this->provider->getProviderName(),
                    ]
                );

                app(SubscriptionNotificationService::class)->notifyPaymentRequiresManualResolution(
                    PlatformPaymentReference::DOMAIN_SPECIALIST,
                    $specialist->id,
                    $payment->id,
                    $invoice->invoice_number,
                    $staleReason,
                    $conn
                );

                return [
                    'success'                    => true,
                    'status'                     => 'requires_manual_resolution',
                    'requires_manual_resolution' => true,
                    'resolution_reason'          => $staleReason,
                    'message'                    => 'Funds verified by gateway, but manual administrative resolution is required because subscription state changed.',
                    'invoice_id'                 => $invoice->id,
                    'specialist_id'              => $specialist->id,
                    'invoice'                    => $this->billingService->serializeInvoice($invoice->fresh(['plan', 'payments'])),
                ];
            }

            // 8. Atomic settlement + shared commercial subscription transition.
            $payment->update([
                'status'             => SpecialistInvoicePayment::STATUS_VERIFIED,
                'payment_method'     => $methodType,
                'transaction_id'     => $gwChargeId,
                'external_reference' => $reference,
                'verified_amount'    => $invoice->total,
                'verified_at'        => $now,
                'verified_by'        => null,
                'verification_notes' => 'Flutterwave gateway verification (authoritative).',
                'processed_at'       => $now,
                'gateway_response'   => $verificationResult['data'] ?? [],
                'metadata'           => array_merge($payment->metadata ?? [], [
                    'gateway_verified'   => true,
                    'provider_reference' => $gwChargeId,
                ]),
            ]);

            $invoice->update([
                'status'  => SpecialistInvoice::STATUS_PAID,
                'paid_at' => $now,
            ]);

            $activatedSub = $this->subscriptionService->activatePaidPlan(
                $specialist,
                $plan,
                $invoice->billing_cycle,
                $invoice->billing_purpose,
                $isProrated && $liveSub && ($liveSub->billing_cycle ?: 'monthly') === $invoice->billing_cycle,
                $conn
            );

            $this->recordAuditLog(
                $conn,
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
                $conn,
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
                $conn,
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

            $downgradeApplied = (bool) ($meta['scheduled_downgrade_applied'] ?? false)
                || ($invoice->billing_purpose === SpecialistInvoice::PURPOSE_RENEWAL
                    && $liveSub
                    && $plan
                    && $liveSub->plan_id !== $plan->id);

            app(SubscriptionNotificationService::class)->notifyPaymentVerifiedAndActivated(
                PlatformPaymentReference::DOMAIN_SPECIALIST,
                $specialist->id,
                $payment->id,
                $invoice->id,
                $invoice->invoice_number,
                $plan?->name ?? 'Specialist Plan',
                $invoice->billing_cycle,
                $downgradeApplied,
                $conn
            );

            return [
                'success'                    => true,
                'status'                     => 'completed',
                'requires_manual_resolution' => false,
                'invoice_id'                 => $invoice->id,
                'specialist_id'              => $specialist->id,
                'activated'                  => true,
                'invoice'                    => $this->billingService->serializeInvoice($invoice->fresh(['plan', 'payments'])),
            ];
        });

        if (!empty($txResult['specialist_id'])) {
            app(SpecialistCapabilityResolver::class)->clearCache((string) $txResult['specialist_id']);
        }

        return $txResult;
    }

    // ── Webhook (routed by stored association, signature preserved) ──────────

    /**
     * Handle a Flutterwave webhook delivery for a Specialist subscription
     * payment. The caller (WebhookController) has already verified the
     * official signature and derived ownership from STORED associations; this
     * handler re-verifies through the same authoritative verification path as
     * the interactive flow (idempotent, duplicate/out-of-order safe).
     */
    public function handleWebhook(array $payload, string $signature): array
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

        // Ownership (expected Specialist) is derived from the stored invoice
        // association inside verifyPayment — never from webhook metadata.
        return $this->verifyPayment($reference);
    }

    /**
     * Record a gateway-reported failure against the owning Specialist invoice.
     * Never activates, never cancels the invoice (funds may still arrive) and
     * never touches the Organization or booking domains.
     */
    private function recordWebhookFailure(string $reference, string $status): void
    {
        $adminConn = TenantBootstrap::connectionName();
        $invoiceStub = $this->locateSpecialistInvoice($adminConn, $reference, $reference, $reference);

        if (!$invoiceStub) {
            return;
        }

        $conn = DB::getDefaultConnection();
        DB::connection($conn)->transaction(function () use ($invoiceStub, $status, $reference, $conn): void {
            DB::connection($conn)->statement(
                "SELECT set_config('app.current_specialist_id', ?, true)",
                [$invoiceStub->specialist_id]
            );

            $payment = SpecialistInvoicePayment::on($conn)
                ->where('specialist_invoice_id', $invoiceStub->id)
                ->where('payment_gateway', $this->provider->getProviderName())
                ->where(function ($q) use ($reference) {
                    $q->where('transaction_id', $reference)->orWhere('external_reference', $reference);
                })
                ->whereNotIn('status', [
                    SpecialistInvoicePayment::STATUS_VERIFIED,
                    SpecialistInvoicePayment::STATUS_FAILED,
                    SpecialistInvoicePayment::STATUS_CANCELLED,
                ])
                ->lockForUpdate()
                ->first();

            if (!$payment) {
                return;
            }

            $payment->update([
                'status'       => $status === 'cancelled'
                    ? SpecialistInvoicePayment::STATUS_CANCELLED
                    : SpecialistInvoicePayment::STATUS_FAILED,
                'processed_at' => Carbon::now(),
            ]);

            $this->recordAuditLog(
                $conn,
                PlatformPaymentAuditLog::ACTION_GATEWAY_FAILED,
                $invoiceStub->id,
                $payment->id,
                [
                    'reference'     => $reference,
                    'gateway_status'=> $status,
                    'source'        => 'webhook',
                ]
            );
        });
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Locate the owning Specialist invoice purely from STORED associations
     * (invoice metadata or the persisted gateway payment attempt) — webhook
     * metadata alone is never trusted.
     */
    private function locateSpecialistInvoice(string $conn, string $lookup, string $gwRef, string $gwChargeId): ?SpecialistInvoice
    {
        $candidates = array_values(array_unique(array_filter(
            [$lookup, $gwRef, $gwChargeId],
            fn ($v) => $v !== ''
        )));

        $invoice = SpecialistInvoice::on($conn)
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

        $payment = SpecialistInvoicePayment::on($conn)
            ->where('payment_gateway', $this->provider->getProviderName())
            ->where(function ($q) use ($candidates) {
                $q->whereIn('transaction_id', $candidates)
                    ->orWhereIn('external_reference', $candidates);
            })
            ->orderByDesc('created_at')
            ->first();

        return $payment
            ? SpecialistInvoice::on($conn)->find($payment->specialist_invoice_id)
            : null;
    }

    /**
     * Build the public callback URL the customer returns to after completing
     * the hosted gateway page.
     *
     * A configured `FLUTTERWAVE_REDIRECT_URL` always wins so the server controls
     * the destination and local development can use a public HTTPS tunnel —
     * Flutterwave rejects localhost/HTTP redirect targets. This mirrors the
     * precedence used by `BookingPaymentService::resolvePaymentRedirectUrl`,
     * and always targets the Specialist portal callback route (which forwards
     * to the plans surface; the redirect is never proof of payment).
     */
    private function resolveGatewayRedirectUrl(): string
    {
        $configuredBase = config('services.flutterwave.redirect_url');

        $base = is_string($configuredBase) && trim($configuredBase) !== ''
            ? $configuredBase
            : (string) config('app.url');

        return rtrim($base, '/') . '/specialist-portal/payment/callback';
    }

    private function assertPaymentMatchesInvoice(array $verificationResult, SpecialistInvoice $invoice): void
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

    private function recordAuditLog(
        string $conn,
        string $action,
        ?string $invoiceId,
        ?string $paymentId,
        array $metadata
    ): void {
        PlatformPaymentAuditLog::on($conn)->create([
            'actor_user_id'  => null,
            'action'         => $action,
            'billing_domain' => PlatformPaymentReference::DOMAIN_SPECIALIST,
            'subject_type'   => $paymentId ? 'specialist_invoice_payment' : 'specialist_invoice',
            'subject_id'     => $paymentId ?: $invoiceId,
            'invoice_id'     => $invoiceId,
            'payment_id'     => $paymentId,
            'metadata'       => $metadata,
        ]);
    }
}
