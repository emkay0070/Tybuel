<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\TrialAlreadyConsumedException;
use App\Http\Controllers\Controller;
use App\Domain\Provider\ProviderTypeRegistry;
use App\Models\Subscription;
use App\Services\OrganizationContext;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use App\Services\BillingService;
use App\Services\UsageService;
use App\Services\Payments\PlatformPaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MembershipController extends Controller
{
    protected PlanService $planService;
    protected SubscriptionService $subscriptionService;
    protected BillingService $billingService;
    protected UsageService $usageService;
    protected OrganizationContext $organizationContext;
    protected PlatformPaymentService $platformPaymentService;

    public function __construct(
        PlanService $planService,
        SubscriptionService $subscriptionService,
        BillingService $billingService,
        UsageService $usageService,
        OrganizationContext $organizationContext,
        PlatformPaymentService $platformPaymentService
    ) {
        $this->planService = $planService;
        $this->subscriptionService = $subscriptionService;
        $this->billingService = $billingService;
        $this->usageService = $usageService;
        $this->organizationContext = $organizationContext;
        $this->platformPaymentService = $platformPaymentService;
    }

    public function index(
        Request $request,
        \App\Services\OrganizationBillingCheckoutService $orgCheckout
    ): JsonResponse {
        $providerId = $request->attributes->get('provider_id');
        $organizationId = $request->attributes->get('organization_id');
        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        $subscription = $organizationId
            ? $this->subscriptionService->getSubscriptionByOrganization($organizationId)
            : ($providerId ? $this->subscriptionService->getSubscriptionByProvider($providerId) : null);
        $status = $this->subscriptionService->checkSubscriptionStatus($providerId);

        $paymentMethods = $orgCheckout->getCustomerPaymentMethods('UGX');
        $gatewayAvailable = $this->platformPaymentService->isFlutterwaveAvailable();
        $gatewayChannels = $this->platformPaymentService->getGatewayChannels('UGX');
        $openInvoice = $organization ? $orgCheckout->getOpenInvoice($organization) : null;

        // An Organization without a subscription is a normal, expected state
        // (e.g. before its trial starts). Return a 200 empty state carrying the
        // trial eligibility so the client can render the offer rather than an
        // error page.
        if (!$subscription) {
            return response()->json([
                'has_subscription'  => false,
                'subscription'      => null,
                'usage'             => null,
                'status'            => $status,
                'payment_available' => $paymentMethods->isNotEmpty(),
                'payment_methods'   => $paymentMethods->all(),
                'gateway_available' => $gatewayAvailable,
                'gateway_channels'  => $gatewayChannels,
                'open_invoice'      => $openInvoice,
            ]);
        }

        $usage = $this->usageService->getUsageBySubscription($subscription->id);
        $paidPending = is_array($subscription->metadata['paid_pending_downgrade'] ?? null)
            ? $subscription->metadata['paid_pending_downgrade']
            : null;
        $scheduledPlanId = $paidPending['plan_id'] ?? ($subscription->metadata['scheduled_plan_id'] ?? null);
        $scheduledPlan = $scheduledPlanId ? $this->planService->getPlanById((string) $scheduledPlanId) : null;

        return response()->json([
            'has_subscription'  => true,
            'subscription'      => $subscription->load('plan'),
            'scheduled_plan'    => $scheduledPlan ? [
                'id'            => $scheduledPlan->id,
                'name'          => $scheduledPlan->name,
                'slug'          => $scheduledPlan->slug,
                'billing_cycle' => $paidPending['billing_cycle'] ?? $subscription->metadata['scheduled_billing_cycle'] ?? $subscription->billing_cycle ?? 'monthly',
                'effective_at'  => $paidPending['effective_at'] ?? $subscription->ends_at?->toIso8601String(),
                'already_paid'  => $paidPending !== null,
            ] : null,
            'usage'             => $usage,
            'status'            => $status,
            'payment_available' => $paymentMethods->isNotEmpty(),
            'payment_methods'   => $paymentMethods->all(),
            'gateway_available' => $gatewayAvailable,
            'gateway_channels'  => $gatewayChannels,
            'open_invoice'      => $openInvoice,
        ]);
    }

    public function plans(Request $request): JsonResponse
    {
        $providerType = $request->query('provider_type');

        if ($providerType === null || $providerType === '') {
            // No explicit discovery type: resolve from the authenticated
            // Provider context instead of defaulting to salon.
            $provider = $request->attributes->get('provider')
                ?: auth()->user()?->currentProvider();
            $providerType = $provider?->providerTypeKey();
        }

        if (!$providerType) {
            throw ValidationException::withMessages([
                'provider_type' => [
                    'A valid provider_type is required when no Provider context is available.',
                ],
            ]);
        }

        if (!app(ProviderTypeRegistry::class)->isSupported($providerType)) {
            throw ValidationException::withMessages([
                'provider_type' => [
                    sprintf('Provider type "%s" is not supported.', $providerType),
                ],
            ]);
        }

        $plans = $this->planService->getActivePlansByProvider($providerType);

        return response()->json([
            'plans' => $plans,
        ]);
    }

    public function plan(string $id): JsonResponse
    {
        $plan = $this->planService->getPlanById($id);

        if (!$plan) {
            return response()->json([
                'message' => 'Plan not found',
            ], 404);
        }

        return response()->json([
            'plan' => $plan,
            'features' => $this->planService->getPlanFeatures($plan->id),
        ]);
    }

    public function usage(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $organizationId = $request->attributes->get('organization_id');
        $subscription = $organizationId
            ? $this->subscriptionService->getSubscriptionByOrganization($organizationId)
            : ($providerId ? $this->subscriptionService->getSubscriptionByProvider($providerId) : null);

        if (!$subscription) {
            return response()->json([
                'has_subscription' => false,
                'usage' => null,
                'summary' => null,
                'limits' => null,
            ]);
        }

        $usage = $this->usageService->syncUsageWithActualData($subscription->id);
        $summary = $this->usageService->getUsageSummary($subscription->id);
        $limits = $this->usageService->checkUsageLimits($subscription->id);

        return response()->json([
            'has_subscription' => true,
            'usage' => $usage,
            'summary' => $summary,
            'limits' => $limits,
        ]);
    }

    public function invoices(
        Request $request,
        \App\Services\OrganizationBillingCheckoutService $orgCheckout
    ): JsonResponse {
        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            $providerId = $request->attributes->get('provider_id');
            $organizationId = $request->attributes->get('organization_id');
            $subscription = $organizationId
                ? $this->subscriptionService->getSubscriptionByOrganization($organizationId)
                : ($providerId ? $this->subscriptionService->getSubscriptionByProvider($providerId) : null);

            if (!$subscription) {
                return response()->json([
                    'has_subscription' => false,
                    'invoices' => [],
                ]);
            }

            $invoices = $this->billingService->getInvoicesBySubscription($subscription->id);

            return response()->json([
                'has_subscription' => true,
                'invoices' => $invoices->load('payments'),
            ]);
        }

        $subscription = $this->subscriptionService->getSubscriptionByOrganization($organization->id);

        return response()->json([
            'has_subscription' => (bool) $subscription,
            'invoices'         => $orgCheckout->listOrganizationInvoices($organization),
        ]);
    }

    public function invoice(
        Request $request,
        string $id,
        \App\Services\OrganizationBillingCheckoutService $orgCheckout
    ): JsonResponse {
        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            return response()->json([
                'message' => 'No organisation resolved for this request.',
            ], 403);
        }

        try {
            return response()->json([
                'invoice' => $orgCheckout->getInvoiceForOrganization($organization, $id),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 403);
        }
    }

    /**
     * Customer-safe manual deposit payment methods configured by TYBUEL.
     */
    public function paymentMethods(\App\Services\OrganizationBillingCheckoutService $orgCheckout): JsonResponse
    {
        $methods = $orgCheckout->getCustomerPaymentMethods('UGX');

        return response()->json([
            'payment_available' => $methods->isNotEmpty(),
            'payment_methods'   => $methods->all(),
        ]);
    }

    /**
     * Prepare or retrieve a manual-deposit checkout invoice for an Organization.
     */
    public function manualCheckout(
        Request $request,
        \App\Services\OrganizationBillingCheckoutService $orgCheckout
    ): JsonResponse {
        $validated = $request->validate([
            'plan_id'       => 'required|uuid|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
            'intent'        => 'nullable|in:renewal,upgrade,cycle_change,reactivation,initial_paid,trial_conversion',
        ]);

        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            return response()->json([
                'success' => false,
                'message' => 'No organisation resolved for this request.',
            ], 409);
        }

        if (!$this->organizationContext->isOwner() && !$this->organizationContext->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Only an organisation owner or admin can initiate subscription checkout.',
            ], 403);
        }

        try {
            $result = $orgCheckout->prepareManualCheckout(
                $organization,
                $validated['plan_id'],
                $validated['billing_cycle'],
                $validated['intent'] ?? null
            );

            return response()->json($result, ($result['existing'] ?? false) ? 200 : 201);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Submit manual deposit reference & optional private proof for an Organization invoice.
     */
    public function submitManualDeposit(
        Request $request,
        string $invoiceId,
        \App\Services\OrganizationBillingCheckoutService $orgCheckout
    ): JsonResponse {
        $validated = $request->validate([
            'payment_method_id'  => 'required|uuid|exists:platform_payment_methods,id',
            'payer_name'         => 'required|string|max:120',
            'external_reference' => 'required|string|min:4|max:120',
            'payer_contact'      => 'nullable|string|max:50',
            'customer_notes'     => 'nullable|string|max:1000',
            'proof'              => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            return response()->json(['message' => 'No organisation resolved for this request.'], 409);
        }

        if (!$this->organizationContext->isOwner() && !$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Only an organisation owner or admin can submit subscription payments.'], 403);
        }

        try {
            $result = $orgCheckout->submitManualDeposit(
                $organization,
                $invoiceId,
                $validated,
                $request->file('proof')
            );

            return response()->json($result, 201);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Cancel an unpaid Organization invoice (never discards submitted pending_verification payments).
     */
    public function cancelInvoice(
        Request $request,
        string $invoiceId,
        \App\Services\OrganizationBillingCheckoutService $orgCheckout
    ): JsonResponse {
        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            return response()->json(['message' => 'No organisation resolved for this request.'], 409);
        }

        if (!$this->organizationContext->isOwner() && !$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Only an organisation owner or admin can cancel an invoice.'], 403);
        }

        try {
            return response()->json([
                'message' => 'Invoice cancelled.',
                'invoice' => $orgCheckout->cancelInvoice($organization, $invoiceId),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Stream a private proof-of-payment file owned by the caller's Organization.
     */
    public function downloadPaymentProof(
        Request $request,
        string $paymentId,
        \App\Services\OrganizationBillingCheckoutService $orgCheckout
    ) {
        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            return response()->json(['message' => 'No organisation resolved for this request.'], 403);
        }

        try {
            return $orgCheckout->streamPaymentProof($organization, $paymentId);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    public function timeline(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $organizationId = $request->attributes->get('organization_id');
        $subscription = $organizationId
            ? $this->subscriptionService->getSubscriptionByOrganization($organizationId)
            : ($providerId ? $this->subscriptionService->getSubscriptionByProvider($providerId) : null);

        if (!$subscription) {
            return response()->json([
                'has_subscription' => false,
                'timeline' => [],
            ]);
        }

        $timeline = $this->billingService->getBillingTimeline($subscription->id);

        return response()->json([
            'has_subscription' => true,
            'timeline' => $timeline,
        ]);
    }

    public function changePlan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id'       => 'required|uuid|exists:plans,id',
            'billing_cycle' => 'nullable|in:monthly,yearly',
        ]);

        $providerId = $request->attributes->get('provider_id');
        $organizationId = $request->attributes->get('organization_id');
        $subscription = $organizationId
            ? $this->subscriptionService->getSubscriptionByOrganization($organizationId)
            : ($providerId ? $this->subscriptionService->getSubscriptionByProvider($providerId) : null);

        if (!$subscription) {
            return $this->subscriptionRequiredResponse();
        }

        $comparison = $this->planService->comparePlans(
            $subscription->plan_id,
            $validated['plan_id']
        );

        try {
            $result = $this->subscriptionService->requestPlanChange(
                $subscription->id,
                $validated['plan_id'],
                $validated['billing_cycle'] ?? null
            );
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }

        if ($result['action'] === 'payment_required') {
            return response()->json([
                'message'          => 'Payment verification is required before activating the upgraded plan.',
                'payment_required' => true,
                'subscription'     => $result['subscription'],
                'invoice'          => $result['invoice'],
                'payable_amount'   => $result['payable_amount'],
                'currency'         => $result['currency'],
                'comparison'       => $comparison,
            ], 202);
        }

        if ($result['action'] === 'downgrade_cancelled') {
            return response()->json([
                'action'              => 'downgrade_cancelled',
                'message'             => 'Scheduled downgrade cancelled. Your current plan remains active.',
                'payment_required'    => false,
                'downgrade_scheduled' => false,
                'effective_at'        => null,
                'subscription'        => $result['subscription'],
                'comparison'          => $comparison,
            ]);
        }

        return response()->json([
            'action'              => $result['action'],
            'message'             => 'Downgrade scheduled for the end of your current billing period.',
            'payment_required'    => false,
            'downgrade_scheduled' => true,
            'effective_at'        => $result['effective_at'],
            'subscription'        => $result['subscription'],
            'comparison'          => $comparison,
        ]);
    }

    public function cancel(Request $request): JsonResponse
    {
        $request->validate([
            'reason' => 'nullable|string',
        ]);

        $providerId = $request->attributes->get('provider_id');
        $organizationId = $request->attributes->get('organization_id');
        $subscription = $organizationId
            ? $this->subscriptionService->getSubscriptionByOrganization($organizationId)
            : ($providerId ? $this->subscriptionService->getSubscriptionByProvider($providerId) : null);

        if (!$subscription) {
            return $this->subscriptionRequiredResponse();
        }

        $subscription = $this->subscriptionService->cancelSubscription(
            $subscription->id,
            $request->reason
        );

        return response()->json([
            'subscription' => $subscription->load('plan'),
            'message' => 'Subscription cancelled successfully',
        ]);
    }

    public function resume(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $organizationId = $request->attributes->get('organization_id');
        $subscription = $organizationId
            ? $this->subscriptionService->getSubscriptionByOrganization($organizationId)
            : ($providerId ? $this->subscriptionService->getSubscriptionByProvider($providerId) : null);

        if (!$subscription) {
            return $this->subscriptionRequiredResponse();
        }

        $subscription = $this->subscriptionService->resumeSubscription($subscription->id);

        return response()->json([
            'subscription' => $subscription->load('plan'),
            'message' => 'Subscription resumed successfully',
        ]);
    }

    /**
     * Explicitly activate the Organization's one-time 30-day trial.
     *
     * Idempotent: repeating the call while the Organization's trial is still
     * running returns the existing trialing subscription instead of failing, so
     * a retried request (or a double-click) never starts a second trial or
     * errors out. Eligibility is enforced entirely by SubscriptionService
     * against the durable `organization_trials` record, so a second trial is
     * refused even after the first subscription is deleted or expires.
     */
    public function startTrial(Request $request): JsonResponse
    {
        $request->validate([
            'plan_id' => 'required|uuid|exists:plans,id',
        ]);

        $providerId = $request->attributes->get('provider_id');
        $existing = $this->subscriptionService->getSubscriptionByProvider($providerId);

        if ($existing) {
            // Idempotent replay: the trial is already running for this Organization.
            if ($existing->status === 'trialing') {
                return response()->json([
                    'has_subscription' => true,
                    'already_started' => true,
                    'subscription' => $existing->load('plan'),
                    'message' => 'Trial already active',
                ]);
            }

            // A live paid subscription already exists.
            if (in_array($existing->status, Subscription::LIVE_STATUSES, true)) {
                return response()->json([
                    'has_subscription' => true,
                    'message' => 'A subscription already exists for this organisation.',
                ], 409);
            }

            // An unpaid self-serve checkout (pending_payment) is not a live
            // subscription and has not consumed the trial, so fall through and
            // let the durable organization_trials guard decide. A historical
            // (cancelled/expired) row means the trial was genuinely used.
            if ($existing->status !== Subscription::STATUS_PENDING_PAYMENT) {
                return response()->json([
                    'has_subscription' => false,
                    'message' => 'This organisation has already used its one-time free trial.',
                ], 409);
            }
        }

        try {
            $subscription = $this->subscriptionService->startTrial(
                $providerId,
                $request->plan_id,
                SubscriptionService::TRIAL_DAYS
            );
        } catch (TrialAlreadyConsumedException $e) {
            return response()->json([
                'has_subscription' => false,
                'message' => 'This organisation has already used its one-time free trial.',
            ], 409);
        } catch (InvalidArgumentException | RuntimeException $e) {
            // No owning Organization (or a live subscription raced past our
            // check). Neither grants a trial.
            return response()->json([
                'has_subscription' => false,
                'message' => $e->getMessage(),
            ], 409);
        }

        return response()->json([
            'has_subscription' => true,
            'already_started' => false,
            'subscription' => $subscription->load('plan'),
            'message' => 'Trial started successfully',
        ], 201);
    }

    /**
     * Start a paid-plan checkout for the caller's Organization.
     *
     * Authorization: only an Organization owner or admin may purchase. The
     * Organization is resolved server-side from the authenticated membership
     * context — a client-supplied Organization or Provider id is never trusted
     * for payment ownership.
     *
     * The checkout creates the Organization-owned subscription in the
     * `pending_payment` (awaiting payment) state together with a pending invoice
     * for it. That state grants NO access: the subscription is activated only
     * when the gateway verifies the payment server-side. A frontend redirect or
     * a success query parameter can never activate it.
     */
    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id'         => 'required|uuid|exists:plans,id',
            'billing_cycle'   => 'required|in:monthly,yearly',
            'email'           => 'required|email',
            'customer_name'   => 'nullable|string|max:255',
            'customer_phone'  => 'nullable|string|max:20',
            'intent'          => 'nullable|in:renewal,upgrade,cycle_change,reactivation,initial_paid,trial_conversion',
            'gateway_channel' => 'nullable|in:mtn_momo,airtel_money',
        ]);

        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            return response()->json([
                'success' => false,
                'message' => 'No organisation resolved for this request.',
            ], 409);
        }

        if (!$this->organizationContext->isOwner() && !$this->organizationContext->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Only an organisation owner or admin can purchase a subscription.',
            ], 403);
        }

        try {
            $result = $this->platformPaymentService->startSubscriptionCheckout(
                $organization,
                $validated['plan_id'],
                $validated['billing_cycle'],
                $validated['email'],
                $validated['customer_name'] ?? null,
                $validated['customer_phone'] ?? null,
                $validated['intent'] ?? null,
                $validated['gateway_channel'] ?? null
            );

            return response()->json($result, 201);

        } catch (ConflictHttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 409);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Subscription checkout failed', [
                'error' => $e->getMessage(),
                'organization_id' => $organization->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to start checkout: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * The Organization's resumable unpaid checkout, if one exists.
     *
     * Makes the backend — not browser storage — the source of truth for an
     * unfinished paid-plan checkout, so an interrupted payment can be recovered
     * after a refresh, a closed tab, cleared browser data or a different device.
     *
     * Resolution and authorization mirror `checkout()` exactly: the Organization
     * is resolved server-side from the authenticated membership context, and
     * only an owner or admin may view the checkout. Returns null when there is
     * nothing to continue (no checkout, already paid, or swept as abandoned).
     */
    public function pendingCheckout(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $organization = $this->organizationContext->getOrganization();

        if (!$organization) {
            return response()->json([
                'success' => false,
                'message' => 'No organisation resolved for this request.',
            ], 409);
        }

        if (!$this->organizationContext->isOwner() && !$this->organizationContext->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Only an organisation owner or admin can view a pending checkout.',
            ], 403);
        }

        $checkout = $this->platformPaymentService->getPendingCheckout($organization);

        return response()->json([
            'has_pending_checkout' => $checkout !== null,
            'checkout'             => $checkout,
        ]);
    }

    /**
     * Actions that mutate a subscription cannot run for an Organization that has
     * none. Report a conflict (not a missing route) using the same
     * `has_subscription` flag as the read endpoints.
     */
    private function subscriptionRequiredResponse(
        string $message = 'No subscription exists for this organisation yet.'
    ): JsonResponse {
        return response()->json([
            'has_subscription' => false,
            'message' => $message,
        ], 409);
    }
}
