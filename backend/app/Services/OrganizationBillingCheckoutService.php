<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformPaymentReference;
use App\Models\Subscription;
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
 * OrganizationBillingCheckoutService — server-authoritative manual deposit
 * checkout, invoice lifecycle, submission, and billing history for Organizations.
 *
 * Reuses existing `subscriptions`, `invoices`, `invoice_payments`, `InvoiceService`,
 * and `SubscriptionService` without creating a duplicate invoice system or
 * changing Organization billing ownership.
 */
class OrganizationBillingCheckoutService
{
    public const INVOICE_EXPIRY_HOURS = 48;

    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly SubscriptionService $subscriptionService,
        private readonly PlanService $planService,
        private readonly ManualDepositReferenceService $referenceService,
        private readonly ManualDepositProofService $proofService
    ) {}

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
     * Prepare or retrieve an eligible Organization manual-deposit checkout invoice.
     *
     * Supports:
     * - Initial paid subscription (no prior subscription)
     * - Trial-to-paid conversion
     * - Mid-cycle paid upgrade (with existing proration rules)
     * - Billing cycle change
     * - Subscription renewal
     * - Reactivation after expiry / cancellation
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     */
    public function prepareManualCheckout(
        Organization $organization,
        string $planId,
        string $billingCycle,
        ?string $intent = null
    ): array {
        $plan = $this->planService->getPlanById($planId);
        $methods = $this->getCustomerPaymentMethods($plan?->currency ?? 'UGX');
        if ($methods->isEmpty()) {
            throw ValidationException::withMessages([
                'payment_method' => ['Manual deposit payment methods are not yet configured by TYBUEL.'],
            ]);
        }

        [$invoice, $canonicalSub, $existing] = $this->resolveOrCreateCheckoutInvoice(
            $organization,
            $planId,
            $billingCycle,
            $intent,
            false,
            $methods
        );

        return $this->formatCheckoutResponse($invoice->load('payments.paymentMethod'), $canonicalSub, $methods, $existing);
    }

    /**
     * Authoritative shared invoice resolution for Flutterwave gateway checkouts.
     * Reuses the same invoice rules (pricing, proration, upgrades, cycle changes,
     * renewals, scheduled downgrades, reactivations, open-invoice single-flight)
     * without requiring manual collection accounts to exist or overwriting a
     * pending manual verification submission.
     *
     * @return array{0: Invoice, 1: ?Subscription, 2: bool}
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     */
    public function resolveOrCreateGatewayInvoice(
        Organization $organization,
        string $planId,
        string $billingCycle,
        ?string $intent = null
    ): array {
        return $this->resolveOrCreateCheckoutInvoice(
            $organization,
            $planId,
            $billingCycle,
            $intent,
            true,
            null
        );
    }

    /**
     * @return array{0: Invoice, 1: ?Subscription, 2: bool}
     */
    private function resolveOrCreateCheckoutInvoice(
        Organization $organization,
        string $planId,
        string $billingCycle,
        ?string $intent,
        bool $forGateway,
        ?Collection $displayedMethods
    ): array {
        if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['Billing cycle must be monthly or yearly.'],
            ]);
        }

        $plan = $this->planService->getPlanById($planId);
        if (!$plan || !$plan->is_active) {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected plan is not available.'],
            ]);
        }

        $representativeProvider = $organization->providers()->orderBy('created_at')->first();
        $providerType = $representativeProvider?->providerTypeKey();
        if ($providerType) {
            $available = $this->planService->getActivePlansByProvider($providerType)->contains('id', $plan->id);
            if (!$available) {
                throw ValidationException::withMessages([
                    'plan_id' => ['The selected plan is not available for this organisation.'],
                ]);
            }
        }

        $targetPrice = (float) ($billingCycle === 'yearly' ? $plan->yearly_price : $plan->monthly_price);
        if ($targetPrice <= 0) {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected plan does not have a valid commercial price.'],
            ]);
        }

        return DB::transaction(function () use (
            $organization,
            $representativeProvider,
            $plan,
            $billingCycle,
            $targetPrice,
            $intent,
            $forGateway,
            $displayedMethods
        ): array {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement(
                    "SELECT pg_advisory_xact_lock(hashtext('org_invoice:' || ?::text))",
                    [$organization->id]
                );
            }

            $this->expireStaleAwaitingInvoices($organization);

            $canonicalSub = $this->subscriptionService->getSubscriptionByOrganization($organization->id);
            $hasLiveActive = $this->isLiveUnexpired($canonicalSub);

            // Look for any currently open manual/transition invoice belonging to this Organization
            $openInvoice = $this->findOpenOrganizationInvoice($organization->id);
            if ($openInvoice) {
                if ($forGateway && ($openInvoice->status === Invoice::STATUS_PENDING_VERIFICATION || $openInvoice->payments->contains('status', InvoicePayment::STATUS_PENDING_VERIFICATION))) {
                    throw new ConflictHttpException(
                        'Invoice ' . $openInvoice->invoice_number . ' already has a submitted manual deposit awaiting administrator verification.'
                    );
                }

                $openMeta = $openInvoice->metadata ?? [];
                $openTargetPlan = $openMeta['target_plan_id'] ?? $openMeta['plan_id'] ?? $openInvoice->subscription?->plan_id;
                $openCycle = $openMeta['billing_cycle'] ?? $openInvoice->subscription?->billing_cycle;

                if ($openTargetPlan === $plan->id && $openCycle === $billingCycle) {
                    return [$openInvoice->load('payments.paymentMethod'), $canonicalSub, true];
                }

                throw new ConflictHttpException(
                    'An open invoice (' . $openInvoice->invoice_number . ') already exists for this organisation. Complete or cancel it before starting another.'
                );
            }

            $now = Carbon::now();

            if ($hasLiveActive && $canonicalSub) {
                $currentPlan = Plan::findOrFail($canonicalSub->plan_id);
                $currentCycle = $canonicalSub->billing_cycle ?: 'monthly';
                $currentPrice = (float) ($currentCycle === 'yearly' ? $currentPlan->yearly_price : $currentPlan->monthly_price);
                $scheduledPlanId = $canonicalSub->metadata['scheduled_plan_id'] ?? null;
                $scheduledCycle = $canonicalSub->metadata['scheduled_billing_cycle'] ?? $currentCycle;

                $isTrial = $canonicalSub->status === 'trialing';
                $isScheduledRenewal = $scheduledPlanId !== null
                    && $plan->id === $scheduledPlanId
                    && ($intent === 'renewal' || $billingCycle === $scheduledCycle);
                $isSamePlanRenewal = ($canonicalSub->plan_id === $plan->id && $currentCycle === $billingCycle)
                    && (!$forGateway || $intent === 'renewal');
                $isRenewal = $isScheduledRenewal || $isSamePlanRenewal;
                $isCycleChange = $currentCycle !== $billingCycle;
                $isUpgrade = $isTrial || $targetPrice > $currentPrice || ($currentCycle === 'monthly' && $billingCycle === 'yearly');

                if ($forGateway && !$isRenewal && !$isUpgrade && !$isCycleChange && $canonicalSub->plan_id === $plan->id && $currentCycle === $billingCycle) {
                    throw new ConflictHttpException('This organisation already has an active subscription.');
                }

                if (!$isRenewal && !$isUpgrade && !$isCycleChange) {
                    throw ValidationException::withMessages([
                        'plan_id' => ['Downgrades on an active paid subscription are scheduled for renewal via plan change.'],
                    ]);
                }

                $billingPurpose = $isTrial
                    ? 'trial_conversion'
                    : ($isRenewal
                        ? 'renewal'
                        : ($targetPrice > $currentPrice ? 'upgrade' : 'cycle_change'));

                $payable = $targetPrice;
                $prorated = false;

                if (
                    !$isTrial
                    && !$isRenewal
                    && $canonicalSub->status === 'active'
                    && $canonicalSub->ends_at
                    && $canonicalSub->ends_at->isFuture()
                ) {
                    $periodStart = $canonicalSub->starts_at
                        ?? ($currentCycle === 'yearly'
                            ? $canonicalSub->ends_at->copy()->subYear()
                            : $canonicalSub->ends_at->copy()->subMonth());
                    $totalSeconds = max(1, $periodStart->diffInSeconds($canonicalSub->ends_at));
                    $remainingSeconds = max(0, $now->diffInSeconds($canonicalSub->ends_at, false));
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

                $invoiceKind = $isRenewal ? 'renewal' : 'plan_upgrade';
                $meta = [
                    'kind'                        => $invoiceKind,
                    'billing_purpose'             => $billingPurpose,
                    'organization_id'             => $organization->id,
                    'subscription_id'             => $canonicalSub->id,
                    'current_plan_id'             => $canonicalSub->plan_id,
                    'target_plan_id'              => $plan->id,
                    'billing_cycle'               => $billingCycle,
                    'full_plan_price'             => $targetPrice,
                    'prorated'                    => $prorated,
                    'scheduled_downgrade_applied' => $isScheduledRenewal && $plan->id !== $canonicalSub->plan_id,
                ];
                if ($displayedMethods !== null) {
                    $meta['displayed_methods_snapshot'] = $this->buildDisplayedMethodsSnapshot($displayedMethods);
                }

                $invoice = $this->invoiceService->generateInvoice([
                    'provider_id'     => $canonicalSub->representativeProviderId(),
                    'subscription_id' => $canonicalSub->id,
                    'status'          => Invoice::STATUS_PENDING,
                    'billing_purpose' => $billingPurpose,
                    'currency'        => $plan->currency ?? 'UGX',
                    'subtotal'        => $payable,
                    'tax'             => 0,
                    'discount'        => 0,
                    'total'           => $payable,
                    'due_date'        => $now->copy()->addHours(self::INVOICE_EXPIRY_HOURS),
                    'expires_at'      => $now->copy()->addHours(self::INVOICE_EXPIRY_HOURS),
                    'line_items'      => [[
                        'description' => ucfirst(str_replace('_', ' ', $billingPurpose)) . ": {$plan->name} ({$billingCycle})" . ($prorated ? ' [Prorated]' : ''),
                        'quantity'    => 1,
                        'unit_price'  => $payable,
                        'total'       => $payable,
                    ]],
                    'metadata'        => $meta,
                ]);

                $this->subscriptionService->recordBillingEvent(
                    $canonicalSub->id,
                    $forGateway ? 'gateway_checkout_started' : 'manual_checkout_started',
                    ($forGateway ? 'Gateway' : 'Manual deposit') . ' checkout invoice generated',
                    [
                        'invoice_id'      => $invoice->id,
                        'billing_purpose' => $billingPurpose,
                        'target_plan_id'  => $plan->id,
                        'billing_cycle'   => $billingCycle,
                        'payable_amount'  => $payable,
                    ]
                );

                return [$invoice->load('payments.paymentMethod'), $canonicalSub, false];
            }

            // Unsubscribed or expired/cancelled Organization: create non-live `pending_payment` subscription + pending invoice
            $hasHistorical = Subscription::where('organization_id', $organization->id)
                ->whereNotIn('status', [Subscription::STATUS_PENDING_PAYMENT, Subscription::STATUS_ABANDONED])
                ->exists();
            $billingPurpose = $hasHistorical ? 'reactivation' : 'initial_paid';

            $pendingSub = $this->subscriptionService->createSubscription([
                'organization_id' => $organization->id,
                'provider_id'     => null,
                'plan_id'         => $plan->id,
                'status'          => Subscription::STATUS_PENDING_PAYMENT,
                'billing_cycle'   => $billingCycle,
                'starts_at'       => $now,
            ]);

            $meta = [
                'kind'            => 'subscription_checkout',
                'billing_purpose' => $billingPurpose,
                'organization_id' => $organization->id,
                'plan_id'         => $plan->id,
                'target_plan_id'  => $plan->id,
                'subscription_id' => $pendingSub->id,
                'billing_cycle'   => $billingCycle,
                'full_plan_price' => $targetPrice,
                'prorated'        => false,
            ];
            if ($displayedMethods !== null) {
                $meta['displayed_methods_snapshot'] = $this->buildDisplayedMethodsSnapshot($displayedMethods);
            }

            $invoice = $this->invoiceService->generateInvoice([
                'provider_id'     => $representativeProvider?->id,
                'subscription_id' => $pendingSub->id,
                'status'          => Invoice::STATUS_PENDING,
                'billing_purpose' => $billingPurpose,
                'currency'        => $plan->currency ?? 'UGX',
                'subtotal'        => $targetPrice,
                'tax'             => 0,
                'discount'        => 0,
                'total'           => $targetPrice,
                'due_date'        => $now->copy()->addHours(self::INVOICE_EXPIRY_HOURS),
                'expires_at'      => $now->copy()->addHours(self::INVOICE_EXPIRY_HOURS),
                'line_items'      => [[
                    'description' => "{$plan->name} Plan ({$billingCycle})",
                    'quantity'    => 1,
                    'unit_price'  => $targetPrice,
                    'total'       => $targetPrice,
                ]],
                'metadata'        => $meta,
            ]);

            return [$invoice->load('payments.paymentMethod'), $canonicalSub, false];
        });
    }

    /**
     * Submit an Organization manual deposit reference and optional private proof.
     * NEVER activates or upgrades the subscription.
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     */
    public function submitManualDeposit(
        Organization $organization,
        string $invoiceId,
        array $data,
        ?UploadedFile $proofFile = null
    ): array {
        $method = PlatformPaymentMethod::find($data['payment_method_id'] ?? null);
        if (!$method || !$method->isConfiguredManualDestination()) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Selected manual payment method is unavailable or not configured.'],
            ]);
        }

        $result = DB::transaction(function () use ($organization, $invoiceId, $method, $data, $proofFile): array {
            $invoice = Invoice::with('subscription')->whereKey($invoiceId)->lockForUpdate()->first();

            if (!$invoice || !$this->invoiceBelongsToOrganization($invoice, $organization->id)) {
                throw new AccessDeniedHttpException('This invoice does not belong to your organisation.');
            }

            if ($invoice->status === Invoice::STATUS_PAID) {
                throw new ConflictHttpException('This invoice has already been paid.');
            }

            if (in_array($invoice->status, [Invoice::STATUS_CANCELLED, Invoice::STATUS_EXPIRED], true)) {
                throw ValidationException::withMessages([
                    'invoice' => ['This invoice is no longer active. Please start a new checkout.'],
                ]);
            }

            $hasPendingPayment = InvoicePayment::where('invoice_id', $invoice->id)
                ->where('status', InvoicePayment::STATUS_PENDING_VERIFICATION)
                ->exists();

            if ($hasPendingPayment || $invoice->status === Invoice::STATUS_PENDING_VERIFICATION) {
                throw new ConflictHttpException(
                    'A deposit submission for this invoice is already awaiting administrator verification.'
                );
            }

            if ($invoice->expires_at && $invoice->expires_at->isPast()) {
                $invoice->update(['status' => Invoice::STATUS_EXPIRED]);
                if ($invoice->subscription && $invoice->subscription->status === Subscription::STATUS_PENDING_PAYMENT) {
                    $invoice->subscription->update(['status' => Subscription::STATUS_ABANDONED]);
                }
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
                $proofReference = $this->proofService->store($proofFile, PlatformPaymentReference::DOMAIN_ORGANIZATION, $invoice->id);
            }

            $paymentId = (string) Str::uuid();
            $refClaim = $this->referenceService->registerPendingSubmission(
                $method,
                PlatformPaymentReference::DOMAIN_ORGANIZATION,
                $invoice->id,
                $paymentId,
                (string) ($data['external_reference'] ?? '')
            );

            $displayedSnapshot = $invoice->metadata['displayed_methods_snapshot'][$method->id] ?? null;
            $displayedDestination = is_array($displayedSnapshot) ? ($displayedSnapshot['destination'] ?? null) : null;
            $destinationChangedSinceDisplay = $displayedDestination !== null
                && trim((string) $displayedDestination) !== trim((string) $method->destination);

            try {
                $payment = new InvoicePayment([
                    'invoice_id'                   => $invoice->id,
                    'platform_payment_method_id'   => $method->id,
                    'status'                       => InvoicePayment::STATUS_PENDING_VERIFICATION,
                    'currency'                     => $invoice->currency,
                    'amount'                       => $invoice->total,
                    'payment_method'               => $method->type,
                    'payment_method_name_snapshot' => $method->name,
                    'method_category_snapshot'     => $method->method_category,
                    'recipient_name_snapshot'      => $method->recipient_name,
                    'destination_snapshot'         => $method->destination,
                    'payer_name'                   => trim((string) $data['payer_name']),
                    'payer_contact'              => isset($data['payer_contact']) ? trim((string) $data['payer_contact']) : null,
                    'payment_gateway'            => null,
                    'transaction_id'             => $normalizedRef,
                    'external_reference'         => $normalizedRef,
                    'proof_reference'            => $proofReference,
                    'customer_notes'             => isset($data['customer_notes']) ? trim((string) $data['customer_notes']) : null,
                    'submitted_at'               => Carbon::now(),
                    'metadata'                   => [
                        'raw_reference'                    => trim((string) $data['external_reference']),
                        'competing_unverified_claim'       => $refClaim['competing_unverified_claim'],
                        'displayed_destination_at_checkout'=> $displayedDestination,
                        'destination_changed_since_display'=> $destinationChangedSinceDisplay,
                    ],
                ]);
                $payment->id = $paymentId;
                $payment->save();
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? null) === '23505') {
                    throw new ConflictHttpException('This transaction reference has already been submitted or used.');
                }
                throw $e;
            }

            $invoice->update([
                'status'         => Invoice::STATUS_PENDING_VERIFICATION,
                'payment_method' => $method->type,
            ]);

            if ($invoice->subscription_id) {
                $this->subscriptionService->recordBillingEvent($invoice->subscription_id, 'manual_deposit_submitted', 'Customer submitted manual deposit details', [
                    'invoice_id'         => $invoice->id,
                    'payment_id'         => $payment->id,
                    'payment_method_id'  => $method->id,
                    'external_reference' => $normalizedRef,
                ]);
            }

            app(SubscriptionNotificationService::class)->notifyPaymentSubmitted(
                PlatformPaymentReference::DOMAIN_ORGANIZATION,
                $organization->id,
                $payment->id,
                $invoice->invoice_number,
                (float) $invoice->total,
                (string) $invoice->currency,
                $normalizedRef
            );

            return [
                'message' => 'Payment submitted successfully. Your payment is awaiting verification.',
                'invoice' => $this->serializeInvoice($invoice->fresh(['subscription.plan', 'payments.paymentMethod'])),
                'payment' => $this->serializePayment($payment->fresh('paymentMethod')),
            ];
        });

        if (!empty($result['__expired'])) {
            throw ValidationException::withMessages([
                'invoice' => ['This checkout invoice has expired. Please generate a new checkout invoice.'],
            ]);
        }

        return $result;
    }

    /**
     * Cancel an Organization invoice ONLY if no submitted payment is awaiting verification.
     *
     * @throws ConflictHttpException
     */
    public function cancelInvoice(Organization $organization, string $invoiceId): array
    {
        return DB::transaction(function () use ($organization, $invoiceId): array {
            $invoice = Invoice::with('subscription')->whereKey($invoiceId)->lockForUpdate()->first();

            if (!$invoice || !$this->invoiceBelongsToOrganization($invoice, $organization->id)) {
                throw new AccessDeniedHttpException('This invoice does not belong to your organisation.');
            }

            if ($invoice->status === Invoice::STATUS_PAID) {
                throw new ConflictHttpException('Cannot cancel a paid invoice.');
            }

            $hasPendingVerification = InvoicePayment::where('invoice_id', $invoice->id)
                ->where('status', InvoicePayment::STATUS_PENDING_VERIFICATION)
                ->exists();

            if ($hasPendingVerification || $invoice->status === Invoice::STATUS_PENDING_VERIFICATION) {
                throw new ConflictHttpException(
                    'Cannot cancel an invoice with a submitted payment awaiting administrator verification.'
                );
            }

            $invoice->update(['status' => Invoice::STATUS_CANCELLED]);

            if ($invoice->subscription && $invoice->subscription->status === Subscription::STATUS_PENDING_PAYMENT) {
                $invoice->subscription->update(['status' => Subscription::STATUS_ABANDONED]);
            }

            return $this->serializeInvoice($invoice->fresh(['subscription.plan', 'payments.paymentMethod']));
        });
    }

    public function listOrganizationInvoices(Organization $organization): array
    {
        $this->expireStaleAwaitingInvoices($organization);

        $subIds = Subscription::where('organization_id', $organization->id)->pluck('id');
        $providerIds = $organization->providers()->pluck('id');

        $invoices = Invoice::with(['subscription.plan', 'payments.paymentMethod'])
            ->where(function ($q) use ($subIds, $providerIds) {
                if ($subIds->isNotEmpty()) {
                    $q->whereIn('subscription_id', $subIds);
                }
                if ($providerIds->isNotEmpty()) {
                    $subIds->isNotEmpty()
                        ? $q->orWhereIn('provider_id', $providerIds)
                        : $q->whereIn('provider_id', $providerIds);
                }
            })
            ->orderByDesc('created_at')
            ->get()
            ->filter(fn (Invoice $inv) => $this->invoiceBelongsToOrganization($inv, $organization->id))
            ->values();

        return $invoices->map(fn (Invoice $inv) => $this->serializeInvoice($inv))->all();
    }

    public function getInvoiceForOrganization(Organization $organization, string $invoiceId): array
    {
        $invoice = Invoice::with(['subscription.plan', 'payments.paymentMethod'])->find($invoiceId);

        if (!$invoice || !$this->invoiceBelongsToOrganization($invoice, $organization->id)) {
            throw new AccessDeniedHttpException('This invoice does not belong to your organisation.');
        }

        return $this->serializeInvoice($invoice);
    }

    public function getOpenInvoice(Organization $organization): ?array
    {
        $this->expireStaleAwaitingInvoices($organization);
        $invoice = $this->findOpenOrganizationInvoice($organization->id, true);

        return $invoice ? $this->serializeInvoice($invoice->load(['subscription.plan', 'payments.paymentMethod'])) : null;
    }

    public function streamPaymentProof(Organization $organization, string $paymentId): StreamedResponse
    {
        $payment = InvoicePayment::with('invoice.subscription')->find($paymentId);

        if (!$payment || !$payment->invoice || !$this->invoiceBelongsToOrganization($payment->invoice, $organization->id)) {
            throw new AccessDeniedHttpException('Payment record does not belong to your organisation.');
        }

        return $this->proofService->stream($payment->proof_reference, 'organization-payment-proof-' . $payment->id);
    }

    public function invoiceBelongsToOrganization(Invoice $invoice, string $organizationId): bool
    {
        if (!empty($invoice->metadata['organization_id'])) {
            return (string) $invoice->metadata['organization_id'] === $organizationId;
        }

        if ($invoice->subscription_id) {
            return (string) $invoice->subscription?->organization_id === $organizationId;
        }

        return (string) $invoice->provider?->organization_id === $organizationId;
    }

    public function serializeInvoice(Invoice $invoice): array
    {
        $meta = $invoice->metadata ?? [];
        $targetPlanId = $meta['target_plan_id'] ?? $meta['plan_id'] ?? $invoice->subscription?->plan_id;
        $targetPlan = $targetPlanId ? Plan::find($targetPlanId) : $invoice->subscription?->plan;

        return [
            'id'              => $invoice->id,
            'invoice_number'  => $invoice->invoice_number,
            'billing_purpose' => $invoice->billing_purpose ?? ($meta['billing_purpose'] ?? $meta['kind'] ?? null),
            'billing_cycle'   => $meta['billing_cycle'] ?? $invoice->subscription?->billing_cycle ?? 'monthly',
            'status'          => $invoice->status,
            'currency'        => $invoice->currency,
            'subtotal'        => (float) $invoice->subtotal,
            'total'           => (float) $invoice->total,
            'full_plan_price'           => isset($meta['full_plan_price'])
                ? (float) $meta['full_plan_price']
                : (float) $invoice->total,
            'prorated'                  => (bool) ($meta['prorated'] ?? false),
            'scheduled_downgrade_applied' => (bool) ($meta['scheduled_downgrade_applied'] ?? false),
            'resolution_status'         => $meta['resolution_status'] ?? null,
            'resolution_reason'         => $meta['resolution_reason'] ?? null,
            'due_date'                  => $invoice->due_date?->toIso8601String(),
            'expires_at'      => $invoice->expires_at?->toIso8601String() ?? $invoice->due_date?->toIso8601String(),
            'paid_at'         => $invoice->paid_at?->toIso8601String(),
            'created_at'      => $invoice->created_at?->toIso8601String(),
            'plan'            => $targetPlan ? [
                'id'            => $targetPlan->id,
                'name'          => $targetPlan->name,
                'slug'          => $targetPlan->slug,
                'monthly_price' => (float) $targetPlan->monthly_price,
                'yearly_price'  => (float) $targetPlan->yearly_price,
                'currency'      => $targetPlan->currency ?? 'UGX',
            ] : null,
            'payments'        => $invoice->payments
                ->sortByDesc('created_at')
                ->map(fn (InvoicePayment $p) => $this->serializePayment($p))
                ->values()
                ->all(),
        ];
    }

    public function serializePayment(InvoicePayment $payment): array
    {
        return [
            'id'                               => $payment->id,
            'status'                           => $payment->status,
            'payment_gateway'                  => $payment->payment_gateway,
            'expected_amount'                  => (float) $payment->amount,
            'verified_amount'    => $payment->verified_amount !== null ? (float) $payment->verified_amount : null,
            'currency'           => $payment->currency,
            'payer_name'         => $payment->payer_name,
            'payer_contact'      => $payment->payer_contact,
            'external_reference' => $payment->external_reference ?? $payment->transaction_id,
            'has_proof'          => !empty($payment->proof_reference),
            'proof_download_url' => !empty($payment->proof_reference)
                ? '/api/v1/membership/payments/' . $payment->id . '/proof'
                : null,
            'customer_notes'                   => $payment->customer_notes,
            'rejection_reason'                 => $payment->rejection_reason,
            'resolution_status'                => $payment->resolution_status,
            'resolution_reason'                => $payment->resolution_reason,
            'destination_changed_since_display'=> (bool) ($payment->metadata['destination_changed_since_display'] ?? false),
            'submitted_at'                     => $payment->submitted_at?->toIso8601String() ?? $payment->created_at?->toIso8601String(),
            'verified_at'        => $payment->verified_at?->toIso8601String(),
            'payment_method'     => $payment->paymentMethod ? [
                'id'              => $payment->paymentMethod->id,
                'name'            => $payment->paymentMethod->name,
                'method_category' => $payment->paymentMethod->method_category,
            ] : null,
        ];
    }

    private function expireStaleAwaitingInvoices(Organization $organization): void
    {
        $subIds = Subscription::where('organization_id', $organization->id)->pluck('id');
        if ($subIds->isEmpty()) {
            return;
        }

        $staleInvoices = Invoice::with('subscription')
            ->whereIn('subscription_id', $subIds)
            ->where('status', Invoice::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', Carbon::now())
            ->whereDoesntHave('payments', function ($q) {
                $q->where('status', InvoicePayment::STATUS_PENDING_VERIFICATION);
            })
            ->get();

        foreach ($staleInvoices as $stale) {
            $stale->update(['status' => Invoice::STATUS_EXPIRED]);
            if ($stale->subscription && $stale->subscription->status === Subscription::STATUS_PENDING_PAYMENT) {
                $stale->subscription->update(['status' => Subscription::STATUS_ABANDONED]);
            }
        }
    }

    private function findOpenOrganizationInvoice(string $organizationId, bool $includeRejected = false): ?Invoice
    {
        $subIds = Subscription::where('organization_id', $organizationId)->pluck('id');
        if ($subIds->isEmpty()) {
            return null;
        }

        $statuses = $includeRejected
            ? [Invoice::STATUS_PENDING, Invoice::STATUS_PENDING_VERIFICATION, Invoice::STATUS_REJECTED]
            : [Invoice::STATUS_PENDING, Invoice::STATUS_PENDING_VERIFICATION];

        return Invoice::with(['subscription.plan', 'payments.paymentMethod'])
            ->whereIn('subscription_id', $subIds)
            ->whereIn('status', $statuses)
            ->orderByDesc('created_at')
            ->first();
    }

    private function isLiveUnexpired(?Subscription $subscription): bool
    {
        if (!$subscription || !in_array($subscription->status, Subscription::LIVE_STATUSES, true)) {
            return false;
        }

        if ($subscription->status === 'trialing' && (!$subscription->trial_ends_at || $subscription->trial_ends_at->isPast())) {
            return false;
        }

        if ($subscription->status === 'active' && $subscription->ends_at && $subscription->ends_at->isPast()) {
            return false;
        }

        return true;
    }

    private function formatCheckoutResponse(
        Invoice $invoice,
        ?Subscription $canonicalSub,
        Collection $methods,
        bool $existing
    ): array {
        return [
            'existing'          => $existing,
            'payment_required'  => true,
            'payment_available' => $methods->isNotEmpty(),
            'payment_methods'   => $methods->values()->all(),
            'current_plan'      => $canonicalSub?->plan ? [
                'id'            => $canonicalSub->plan->id,
                'name'          => $canonicalSub->plan->name,
                'slug'          => $canonicalSub->plan->slug,
                'status'        => $canonicalSub->status,
                'billing_cycle' => $canonicalSub->billing_cycle,
                'ends_at'       => $canonicalSub->ends_at?->toIso8601String(),
            ] : null,
            'invoice'           => $this->serializeInvoice($invoice),
            'message'           => 'Complete the manual deposit instructions below and submit your transaction reference for verification.',
        ];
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
