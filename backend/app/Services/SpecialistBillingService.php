<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformPaymentReference;
use App\Models\Specialist;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * SpecialistBillingService — authoritative invoice creation, checkout preparation,
 * pricing, manual deposit submission, and billing history for global Specialist
 * subscriptions.
 *
 * Completely independent of Organization `invoices` / `subscriptions`.
 */
class SpecialistBillingService
{
    public const INVOICE_EXPIRY_HOURS = 48;

    public function __construct(
        private readonly ManualDepositReferenceService $referenceService,
        private readonly ManualDepositProofService $proofService
    ) {}

    /**
     * Customer-safe manual payment methods available for Specialist subscriptions.
     */
    public function getCustomerPaymentMethods(string $currency = 'UGX'): Collection
    {
        return PlatformPaymentMethod::configuredManual()
            ->where('currency', strtoupper($currency))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (PlatformPaymentMethod $method) => $method->toCustomerArray())
            ->values();
    }

    /**
     * Create an authoritative Specialist invoice for a target plan & billing cycle.
     * Supports unsubscribed/expired Specialists as well as trial conversions,
     * mid-cycle upgrades, cycle changes, and renewals.
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     */
    public function createInvoice(
        Specialist $specialist,
        Plan $plan,
        string $billingCycle,
        string $billingPurpose,
        ?SpecialistSubscription $subscription = null,
        ?string $connection = null
    ): SpecialistInvoice {
        if (!$plan->is_active || $plan->provider_type !== 'specialist' || $plan->slug === 'specialist-free') {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected Specialist plan is not available.'],
            ]);
        }

        if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['Billing cycle must be monthly or yearly.'],
            ]);
        }

        $targetPrice = (float) ($billingCycle === 'yearly' ? $plan->yearly_price : $plan->monthly_price);
        if ($targetPrice <= 0) {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected Specialist plan does not have a valid commercial price.'],
            ]);
        }

        $conn = $connection ?? DB::getDefaultConnection();

        try {
            return DB::connection($conn)->transaction(function () use (
                $specialist,
                $plan,
                $billingCycle,
                $billingPurpose,
                $subscription,
                $targetPrice,
                $conn
            ): SpecialistInvoice {
                $db = DB::connection($conn);

                $db->statement(
                    "SELECT set_config('app.current_specialist_id', ?, true)",
                    [$specialist->id]
                );

                // Serialize concurrent invoice creation for the same Specialist even
                // when no subscription or invoice row exists yet.
                if ($db->getDriverName() === 'pgsql') {
                    $db->statement(
                        "SELECT pg_advisory_xact_lock(hashtext('specialist_invoice:' || ?::text))",
                        [$specialist->id]
                    );
                }

                $this->expireStaleAwaitingInvoices($specialist->id, $conn);

                $openInvoice = SpecialistInvoice::on($conn)
                    ->where('specialist_id', $specialist->id)
                    ->whereIn('status', [
                        SpecialistInvoice::STATUS_AWAITING_PAYMENT,
                        SpecialistInvoice::STATUS_PENDING_VERIFICATION,
                    ])
                    ->lockForUpdate()
                    ->first();

                if ($openInvoice) {
                    throw new ConflictHttpException(
                        'An open invoice already exists for this specialist. Complete or cancel it before starting another.'
                    );
                }

                [$payable, $prorated, $fullPrice] = $this->calculateAuthoritativeTotal(
                    $plan,
                    $billingCycle,
                    $billingPurpose,
                    $subscription,
                    $conn
                );

                $now = Carbon::now();
                $periodStartsAt = $now;
                $periodEndsAt = $billingCycle === 'yearly'
                    ? $now->copy()->addYear()
                    : $now->copy()->addMonth();

                return SpecialistInvoice::on($conn)->create([
                    'specialist_id'              => $specialist->id,
                    'specialist_subscription_id' => $subscription?->id,
                    'plan_id'                    => $plan->id,
                    'invoice_number'             => $this->generateUniqueInvoiceNumber(),
                    'billing_purpose'            => $billingPurpose,
                    'billing_cycle'              => $billingCycle,
                    'status'                     => SpecialistInvoice::STATUS_AWAITING_PAYMENT,
                    'currency'                   => $plan->currency ?? 'UGX',
                    'subtotal'                   => $payable,
                    'tax'                        => 0,
                    'discount'                   => 0,
                    'total'                      => $payable,
                    'period_starts_at'           => $periodStartsAt,
                    'period_ends_at'             => $periodEndsAt,
                    'expires_at'                 => $now->copy()->addHours(self::INVOICE_EXPIRY_HOURS),
                    'metadata'                   => [
                        'prorated'                    => $prorated,
                        'full_plan_price'             => $fullPrice,
                        'current_plan_id'             => $subscription?->plan_id,
                        'scheduled_downgrade_applied' => $billingPurpose === SpecialistInvoice::PURPOSE_RENEWAL
                            && $subscription
                            && $subscription->plan_id !== $plan->id,
                    ],
                ]);
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw new ConflictHttpException(
                    'An open invoice already exists for this specialist. Complete or cancel it before starting another.'
                );
            }
            throw $e;
        }
    }

    /**
     * Prepare or retrieve an eligible checkout invoice for any valid Specialist purchase scenario.
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     */
    public function prepareCheckout(
        Specialist $specialist,
        string $planId,
        string $billingCycle,
        ?string $intent = null,
        ?string $connection = null
    ): array {
        $plan = Plan::findOrFail($planId);

        if (!$plan->is_active || $plan->provider_type !== 'specialist' || $plan->slug === 'specialist-free') {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected Specialist plan is not available.'],
            ]);
        }

        if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['Billing cycle must be monthly or yearly.'],
            ]);
        }

        $methods = $this->getCustomerPaymentMethods($plan->currency ?? 'UGX');

        // FW-2: the specialist may pay via the shared Flutterwave gateway even
        // when no manual collection account is configured (and vice versa).
        $platformPayments = app(\App\Services\Payments\PlatformPaymentService::class);
        $gatewayAvailable = $platformPayments->isFlutterwaveAvailable();
        $gatewayChannels = $gatewayAvailable
            ? $platformPayments->getGatewayChannels($plan->currency ?? 'UGX')
            : [];
        $gatewayAvailable = $gatewayAvailable && count($gatewayChannels) > 0;

        if ($methods->isEmpty() && !$gatewayAvailable) {
            throw ValidationException::withMessages([
                'payment_method' => ['Manual deposit payment methods are not yet configured by TYBUEL.'],
            ]);
        }

        $conn = $connection ?? DB::getDefaultConnection();

        return DB::connection($conn)->transaction(function () use (
            $specialist,
            $plan,
            $billingCycle,
            $intent,
            $methods,
            $gatewayAvailable,
            $gatewayChannels,
            $conn
        ): array {
            $db = DB::connection($conn);
            $db->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specialist->id]);
            if ($db->getDriverName() === 'pgsql') {
                $db->statement(
                    "SELECT pg_advisory_xact_lock(hashtext('specialist_invoice:' || ?::text))",
                    [$specialist->id]
                );
            }

            $this->expireStaleAwaitingInvoices($specialist->id, $conn);

            $subscription = SpecialistSubscription::on($conn)
                ->with('plan')
                ->where('specialist_id', $specialist->id)
                ->canonical()
                ->first();

            $billingPurpose = $this->resolveBillingPurpose($subscription, $plan, $billingCycle, $intent);

            // Check existing open invoice first: retrieve if identical, reject 409 if different or awaiting verification for another transition
            $openInvoice = SpecialistInvoice::on($conn)
                ->with(['plan', 'payments.paymentMethod'])
                ->where('specialist_id', $specialist->id)
                ->whereIn('status', [
                    SpecialistInvoice::STATUS_AWAITING_PAYMENT,
                    SpecialistInvoice::STATUS_PENDING_VERIFICATION,
                ])
                ->lockForUpdate()
                ->first();

            if ($openInvoice) {
                if (
                    $openInvoice->plan_id === $plan->id
                    && $openInvoice->billing_cycle === $billingCycle
                ) {
                    return $this->formatCheckoutResponse($openInvoice, $subscription, $methods, true, $gatewayAvailable, $gatewayChannels);
                }

                throw new ConflictHttpException(
                    'You already have an open invoice (' . $openInvoice->invoice_number . '). Complete or cancel it before starting a different plan purchase.'
                );
            }

            $invoice = $this->createInvoice(
                $specialist,
                $plan,
                $billingCycle,
                $billingPurpose,
                $subscription,
                $conn
            );
            $meta = $invoice->metadata ?? [];
            $meta['displayed_methods_snapshot'] = $this->buildDisplayedMethodsSnapshot($methods);
            $invoice->update(['metadata' => $meta]);
            $invoice->load(['plan', 'payments.paymentMethod']);

            return $this->formatCheckoutResponse($invoice, $subscription, $methods, false, $gatewayAvailable, $gatewayChannels);
        });
    }

    /**
     * Submit a manual deposit reference (and optional private proof) for a Specialist invoice.
     * NEVER activates the subscription or unlocks capabilities.
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     */
    public function submitManualDeposit(
        Specialist $specialist,
        string $invoiceId,
        array $data,
        ?UploadedFile $proofFile = null,
        ?string $connection = null
    ): array {
        $method = PlatformPaymentMethod::find($data['payment_method_id'] ?? null);
        if (!$method || !$method->isConfiguredManualDestination()) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Selected manual payment method is unavailable or not configured.'],
            ]);
        }

        $conn = $connection ?? DB::getDefaultConnection();

        $result = DB::connection($conn)->transaction(function () use (
            $specialist,
            $invoiceId,
            $method,
            $data,
            $proofFile,
            $conn
        ): array {
            $db = DB::connection($conn);
            $db->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specialist->id]);

            $invoice = SpecialistInvoice::on($conn)
                ->where('id', $invoiceId)
                ->where('specialist_id', $specialist->id)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                throw new AccessDeniedHttpException('Invoice not found for this specialist.');
            }

            if ($invoice->status === SpecialistInvoice::STATUS_PAID) {
                throw new ConflictHttpException('This invoice has already been paid.');
            }

            if (in_array($invoice->status, [SpecialistInvoice::STATUS_CANCELLED, SpecialistInvoice::STATUS_EXPIRED], true)) {
                throw ValidationException::withMessages([
                    'invoice' => ['This invoice is no longer active. Please start a new checkout.'],
                ]);
            }

            $hasPendingPayment = SpecialistInvoicePayment::on($conn)
                ->where('specialist_invoice_id', $invoice->id)
                ->where('status', SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION)
                ->exists();

            if ($hasPendingPayment || $invoice->status === SpecialistInvoice::STATUS_PENDING_VERIFICATION) {
                throw new ConflictHttpException(
                    'A deposit submission for this invoice is already awaiting administrator verification.'
                );
            }

            if ($invoice->expires_at && $invoice->expires_at->isPast()) {
                $invoice->update(['status' => SpecialistInvoice::STATUS_EXPIRED]);
                return ['__expired' => true];
            }

            if (strtoupper((string) $method->currency) !== strtoupper((string) $invoice->currency)) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Payment method currency does not match the invoice currency.'],
                ]);
            }

            $normalizedRef = $this->referenceService->normalizeReference(
                $method,
                (string) ($data['external_reference'] ?? '')
            );

            $proofReference = null;
            if ($proofFile !== null) {
                $proofReference = $this->proofService->store($proofFile, PlatformPaymentReference::DOMAIN_SPECIALIST, $invoice->id);
            }

            $paymentId = (string) Str::uuid();
            $refClaim = $this->referenceService->registerPendingSubmission(
                $method,
                PlatformPaymentReference::DOMAIN_SPECIALIST,
                $invoice->id,
                $paymentId,
                (string) ($data['external_reference'] ?? ''),
                $conn
            );

            $displayedSnapshot = $invoice->metadata['displayed_methods_snapshot'][$method->id] ?? null;
            $displayedDestination = is_array($displayedSnapshot) ? ($displayedSnapshot['destination'] ?? null) : null;
            $destinationChangedSinceDisplay = $displayedDestination !== null
                && trim((string) $displayedDestination) !== trim((string) $method->destination);

            try {
                $payment = new SpecialistInvoicePayment([
                    'specialist_invoice_id'        => $invoice->id,
                    'specialist_id'                => $specialist->id,
                    'platform_payment_method_id'   => $method->id,
                    'status'                       => SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION,
                    'expected_amount'              => $invoice->total,
                    'currency'                     => $invoice->currency,
                    'payment_method_name_snapshot' => $method->name,
                    'method_category_snapshot'     => $method->method_category,
                    'recipient_name_snapshot'      => $method->recipient_name,
                    'destination_snapshot'         => $method->destination,
                    'payer_name'                   => trim((string) $data['payer_name']),
                    'payer_contact'              => isset($data['payer_contact']) ? trim((string) $data['payer_contact']) : null,
                    'external_reference'         => $normalizedRef,
                    'proof_reference'            => $proofReference,
                    'customer_notes'             => isset($data['customer_notes']) ? trim((string) $data['customer_notes']) : null,
                    'submitted_at'               => Carbon::now(),
                    'metadata'                   => [
                        'raw_reference'                     => trim((string) $data['external_reference']),
                        'competing_unverified_claim'        => $refClaim['competing_unverified_claim'],
                        'displayed_destination_at_checkout' => $displayedDestination,
                        'destination_changed_since_display' => $destinationChangedSinceDisplay,
                    ],
                ]);
                $payment->id = $paymentId;
                $payment->setConnection($conn);
                $payment->save();
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? null) === '23505') {
                    throw new ConflictHttpException(
                        'This transaction reference has already been submitted or used.'
                    );
                }
                throw $e;
            }

            $invoice->update([
                'status' => SpecialistInvoice::STATUS_PENDING_VERIFICATION,
            ]);

            app(SubscriptionNotificationService::class)->notifyPaymentSubmitted(
                PlatformPaymentReference::DOMAIN_SPECIALIST,
                $specialist->id,
                $payment->id,
                $invoice->invoice_number,
                (float) $invoice->total,
                (string) $invoice->currency,
                $normalizedRef,
                $conn
            );

            return [
                'message' => 'Payment submitted successfully. Your payment is awaiting verification.',
                'invoice' => $this->serializeInvoice($invoice->fresh(['plan', 'payments.paymentMethod'])),
                'payment' => $this->serializePayment($payment->fresh('paymentMethod')),
            ];
        });

        if (!empty($result['__expired'])) {
            throw ValidationException::withMessages([
                'invoice' => ['This checkout invoice has expired. Please start a new checkout.'],
            ]);
        }

        return $result;
    }

    /**
     * Cancel an open Specialist invoice ONLY when no submitted payment is awaiting verification.
     *
     * @throws ConflictHttpException
     */
    public function cancelInvoice(Specialist $specialist, string $invoiceId): array
    {
        return DB::transaction(function () use ($specialist, $invoiceId): array {
            DB::statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specialist->id]);

            $invoice = SpecialistInvoice::where('id', $invoiceId)
                ->where('specialist_id', $specialist->id)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                throw new AccessDeniedHttpException('Invoice not found for this specialist.');
            }

            if ($invoice->status === SpecialistInvoice::STATUS_PAID) {
                throw new ConflictHttpException('Cannot cancel a paid invoice.');
            }

            $hasPendingVerification = SpecialistInvoicePayment::where('specialist_invoice_id', $invoice->id)
                ->where('status', SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION)
                ->exists();

            if ($hasPendingVerification || $invoice->status === SpecialistInvoice::STATUS_PENDING_VERIFICATION) {
                throw new ConflictHttpException(
                    'Cannot cancel an invoice with a submitted payment awaiting administrator verification.'
                );
            }

            $invoice->update(['status' => SpecialistInvoice::STATUS_CANCELLED]);

            return $this->serializeInvoice($invoice->fresh(['plan', 'payments.paymentMethod']));
        });
    }

    public function listInvoices(Specialist $specialist): array
    {
        DB::transaction(function () use ($specialist) {
            DB::statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specialist->id]);
            $this->expireStaleAwaitingInvoices($specialist->id);
        });

        $invoices = SpecialistInvoice::with(['plan', 'payments.paymentMethod'])
            ->where('specialist_id', $specialist->id)
            ->orderByDesc('created_at')
            ->get();

        return $invoices->map(fn (SpecialistInvoice $invoice) => $this->serializeInvoice($invoice))->values()->all();
    }

    public function getInvoiceForSpecialist(Specialist $specialist, string $invoiceId): array
    {
        $invoice = SpecialistInvoice::with(['plan', 'payments.paymentMethod'])
            ->where('id', $invoiceId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$invoice) {
            throw new AccessDeniedHttpException('Invoice not found for this specialist.');
        }

        return $this->serializeInvoice($invoice);
    }

    public function getOpenInvoice(Specialist $specialist): ?array
    {
        $this->expireStaleAwaitingInvoices($specialist->id);

        $invoice = SpecialistInvoice::with(['plan', 'payments.paymentMethod'])
            ->where('specialist_id', $specialist->id)
            ->whereIn('status', [
                SpecialistInvoice::STATUS_AWAITING_PAYMENT,
                SpecialistInvoice::STATUS_PENDING_VERIFICATION,
                SpecialistInvoice::STATUS_REJECTED,
            ])
            ->orderByDesc('created_at')
            ->first();

        return $invoice ? $this->serializeInvoice($invoice) : null;
    }

    public function streamPaymentProof(Specialist $specialist, string $paymentId): StreamedResponse
    {
        $payment = SpecialistInvoicePayment::where('id', $paymentId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$payment) {
            throw new AccessDeniedHttpException('Payment record not found for this specialist.');
        }

        return $this->proofService->stream($payment->proof_reference, 'specialist-payment-proof-' . $payment->id);
    }

    public function serializeInvoice(SpecialistInvoice $invoice): array
    {
        return [
            'id'              => $invoice->id,
            'invoice_number'  => $invoice->invoice_number,
            'billing_purpose' => $invoice->billing_purpose,
            'billing_cycle'   => $invoice->billing_cycle,
            'status'          => $invoice->status,
            'currency'        => $invoice->currency,
            'subtotal'        => (float) $invoice->subtotal,
            'total'           => (float) $invoice->total,
            'full_plan_price'           => isset($invoice->metadata['full_plan_price'])
                ? (float) $invoice->metadata['full_plan_price']
                : (float) $invoice->total,
            'prorated'                  => (bool) ($invoice->metadata['prorated'] ?? false),
            'scheduled_downgrade_applied' => (bool) ($invoice->metadata['scheduled_downgrade_applied'] ?? false),
            'resolution_status'         => $invoice->metadata['resolution_status'] ?? null,
            'resolution_reason'         => $invoice->metadata['resolution_reason'] ?? null,
            'expires_at'                => $invoice->expires_at?->toIso8601String(),
            'paid_at'         => $invoice->paid_at?->toIso8601String(),
            'created_at'      => $invoice->created_at?->toIso8601String(),
            'plan'            => $invoice->plan ? [
                'id'            => $invoice->plan->id,
                'name'          => $invoice->plan->name,
                'slug'          => $invoice->plan->slug,
                'monthly_price' => (float) $invoice->plan->monthly_price,
                'yearly_price'  => (float) $invoice->plan->yearly_price,
                'currency'      => $invoice->plan->currency ?? 'UGX',
            ] : null,
            'payments'        => $invoice->payments
                ->sortByDesc('created_at')
                ->map(fn (SpecialistInvoicePayment $p) => $this->serializePayment($p))
                ->values()
                ->all(),
        ];
    }

    public function serializePayment(SpecialistInvoicePayment $payment): array
    {
        return [
            'id'                 => $payment->id,
            'status'             => $payment->status,
            'expected_amount'    => (float) $payment->expected_amount,
            'verified_amount'    => $payment->verified_amount !== null ? (float) $payment->verified_amount : null,
            'currency'           => $payment->currency,
            'payer_name'         => $payment->payer_name,
            'payer_contact'      => $payment->payer_contact,
            'external_reference' => $payment->external_reference,
            'has_proof'          => !empty($payment->proof_reference),
            'proof_download_url' => !empty($payment->proof_reference)
                ? '/api/v1/specialist-portal/payments/' . $payment->id . '/proof'
                : null,
            'customer_notes'                   => $payment->customer_notes,
            'rejection_reason'                 => $payment->rejection_reason,
            'resolution_status'                => $payment->resolution_status,
            'resolution_reason'                => $payment->resolution_reason,
            'destination_changed_since_display'=> (bool) ($payment->metadata['destination_changed_since_display'] ?? false),
            'submitted_at'                     => $payment->submitted_at?->toIso8601String(),
            'verified_at'        => $payment->verified_at?->toIso8601String(),
            // FW-2: Flutterwave gateway attempt details (never credentials).
            'payment_gateway'     => $payment->payment_gateway,
            'payment_method_code' => $payment->payment_method,
            'transaction_id'      => $payment->transaction_id,
            'gateway_response'    => $payment->gateway_response,
            'payment_method'     => $payment->paymentMethod ? [
                'id'              => $payment->paymentMethod->id,
                'name'            => $payment->paymentMethod->name,
                'method_category' => $payment->paymentMethod->method_category,
            ] : null,
        ];
    }

    private function expireStaleAwaitingInvoices(string $specialistId, ?string $connection = null): void
    {
        $conn = $connection ?? DB::getDefaultConnection();

        SpecialistInvoice::on($conn)
            ->where('specialist_id', $specialistId)
            ->where('status', SpecialistInvoice::STATUS_AWAITING_PAYMENT)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', Carbon::now())
            ->whereDoesntHave('payments', function ($q) {
                $q->where('status', SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION)
                    // FW-2: never expire (and thereby discard) an invoice that
                    // still has an unresolved Flutterwave charge attempt — funds
                    // may still arrive for it.
                    ->orWhere(function ($gateway) {
                        $gateway->whereNotNull('payment_gateway')
                            ->whereIn('status', [
                                SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT,
                                SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION,
                            ]);
                    });
            })
            ->update(['status' => SpecialistInvoice::STATUS_EXPIRED]);
    }

    private function calculateAuthoritativeTotal(
        Plan $plan,
        string $billingCycle,
        string $billingPurpose,
        ?SpecialistSubscription $subscription,
        string $conn
    ): array {
        $targetPrice = (float) ($billingCycle === 'yearly' ? $plan->yearly_price : $plan->monthly_price);
        $payable = $targetPrice;
        $prorated = false;
        $now = Carbon::now();

        if (
            in_array($billingPurpose, [SpecialistInvoice::PURPOSE_UPGRADE, SpecialistInvoice::PURPOSE_CYCLE_CHANGE], true)
            && $subscription
            && $subscription->status === SpecialistSubscription::STATUS_ACTIVE
            && $subscription->ends_at
            && $subscription->ends_at->isFuture()
        ) {
            $currentPlan = Plan::on($conn)->find($subscription->plan_id);
            $currentCycle = $subscription->billing_cycle ?: 'monthly';
            if ($currentPlan) {
                $currentPrice = (float) ($currentCycle === 'yearly'
                    ? $currentPlan->yearly_price
                    : $currentPlan->monthly_price);
                $periodStart = $subscription->starts_at
                    ?? ($currentCycle === 'yearly'
                        ? $subscription->ends_at->copy()->subYear()
                        : $subscription->ends_at->copy()->subMonth());
                $totalSeconds = max(1, $periodStart->diffInSeconds($subscription->ends_at));
                $remainingSeconds = max(0, $now->diffInSeconds($subscription->ends_at, false));
                $ratio = min(1.0, $remainingSeconds / $totalSeconds);

                if ($currentCycle === $billingCycle && $targetPrice > $currentPrice) {
                    $payable = max(1.0, round(($targetPrice - $currentPrice) * $ratio, 2));
                    $prorated = true;
                } elseif ($currentCycle === 'monthly' && $billingCycle === 'yearly') {
                    $unusedCredit = round($currentPrice * $ratio, 2);
                    $payable = max(1.0, round($targetPrice - $unusedCredit, 2));
                    $prorated = true;
                }
            }
        }

        return [$payable, $prorated, $targetPrice];
    }

    private function resolveBillingPurpose(
        ?SpecialistSubscription $subscription,
        Plan $targetPlan,
        string $targetCycle,
        ?string $intent
    ): string {
        if (!$subscription) {
            return SpecialistInvoice::PURPOSE_INITIAL_PAID;
        }

        if ($subscription->status === SpecialistSubscription::STATUS_TRIALING && $subscription->isActive()) {
            return SpecialistInvoice::PURPOSE_TRIAL_CONVERSION;
        }

        if (!$subscription->isActive()) {
            return SpecialistInvoice::PURPOSE_REACTIVATION;
        }

        $currentPlan = $subscription->plan;
        $currentCycle = $subscription->billing_cycle ?: 'monthly';
        $currentPrice = $currentPlan
            ? (float) ($currentCycle === 'yearly' ? $currentPlan->yearly_price : $currentPlan->monthly_price)
            : 0.0;
        $targetPrice = (float) ($targetCycle === 'yearly' ? $targetPlan->yearly_price : $targetPlan->monthly_price);

        $scheduledPlanId = $subscription->metadata['scheduled_plan_id'] ?? null;
        $scheduledCycle = $subscription->metadata['scheduled_billing_cycle'] ?? $currentCycle;

        if ($scheduledPlanId && $scheduledPlanId === $targetPlan->id && ($intent === SpecialistInvoice::PURPOSE_RENEWAL || $targetCycle === $scheduledCycle)) {
            return SpecialistInvoice::PURPOSE_RENEWAL;
        }

        if ($subscription->plan_id === $targetPlan->id && $currentCycle === $targetCycle) {
            return SpecialistInvoice::PURPOSE_RENEWAL;
        }

        if ($intent === SpecialistInvoice::PURPOSE_RENEWAL && $subscription->plan_id === $targetPlan->id) {
            return SpecialistInvoice::PURPOSE_RENEWAL;
        }

        if ($targetPrice > $currentPrice) {
            return SpecialistInvoice::PURPOSE_UPGRADE;
        }

        if ($currentCycle !== $targetCycle) {
            return SpecialistInvoice::PURPOSE_CYCLE_CHANGE;
        }

        throw ValidationException::withMessages([
            'plan_id' => ['Downgrades on an active paid subscription are scheduled at renewal via plan change.'],
        ]);
    }

    private function formatCheckoutResponse(
        SpecialistInvoice $invoice,
        ?SpecialistSubscription $subscription,
        Collection $paymentMethods,
        bool $existing,
        bool $gatewayAvailable = false,
        array $gatewayChannels = []
    ): array {
        return [
            'existing'           => $existing,
            'payment_required'   => true,
            'payment_available'  => $paymentMethods->isNotEmpty(),
            'gateway_available'  => $gatewayAvailable,
            'gateway_channels'   => $gatewayChannels,
            'payment_methods'    => $paymentMethods->values()->all(),
            'current_plan'       => $subscription?->plan ? [
                'id'            => $subscription->plan->id,
                'name'          => $subscription->plan->name,
                'slug'          => $subscription->plan->slug,
                'status'        => $subscription->status,
                'billing_cycle' => $subscription->billing_cycle,
                'ends_at'       => $subscription->ends_at?->toIso8601String(),
            ] : null,
            'invoice'            => $this->serializeInvoice($invoice),
            'message'            => ($paymentMethods->isNotEmpty() || $gatewayAvailable)
                ? 'Choose a payment method below to complete checkout.'
                : 'Complete the manual deposit instructions below and submit your transaction reference for verification.',
        ];
    }

    private function generateUniqueInvoiceNumber(): string
    {
        return 'SINV-' . Carbon::now()->format('Ymd') . '-' . strtoupper(Str::random(8));
    }

    private function buildDisplayedMethodsSnapshot(Collection $methods): array
    {
        $snapshot = [];
        foreach ($methods as $method) {
            $id = is_array($method) ? ($method['id'] ?? null) : ($method->id ?? null);
            if (!$id) {
                continue;
            }
            $snapshot[$id] = [
                'name'           => is_array($method) ? ($method['name'] ?? null) : ($method->name ?? null),
                'recipient_name' => is_array($method) ? ($method['recipient_name'] ?? null) : ($method->recipient_name ?? null),
                'destination'    => is_array($method) ? ($method['destination'] ?? null) : ($method->destination ?? null),
                'captured_at'    => Carbon::now()->toIso8601String(),
            ];
        }
        return $snapshot;
    }
}
