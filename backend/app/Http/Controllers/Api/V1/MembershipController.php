<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\TrialAlreadyConsumedException;
use App\Http\Controllers\Controller;
use App\Domain\Provider\ProviderTypeRegistry;
use App\Models\Subscription;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use App\Services\BillingService;
use App\Services\UsageService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class MembershipController extends Controller
{
    protected PlanService $planService;
    protected SubscriptionService $subscriptionService;
    protected BillingService $billingService;
    protected UsageService $usageService;

    public function __construct(
        PlanService $planService,
        SubscriptionService $subscriptionService,
        BillingService $billingService,
        UsageService $usageService
    ) {
        $this->planService = $planService;
        $this->subscriptionService = $subscriptionService;
        $this->billingService = $billingService;
        $this->usageService = $usageService;
    }

    public function index(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $subscription = $this->subscriptionService->getSubscriptionByProvider($providerId);
        $status = $this->subscriptionService->checkSubscriptionStatus($providerId);

        // An Organization without a subscription is a normal, expected state
        // (e.g. before its trial starts). Return a 200 empty state carrying the
        // trial eligibility so the client can render the offer rather than an
        // error page.
        if (!$subscription) {
            return response()->json([
                'has_subscription' => false,
                'subscription' => null,
                'usage' => null,
                'status' => $status,
            ]);
        }

        $usage = $this->usageService->getUsageBySubscription($subscription->id);

        return response()->json([
            'has_subscription' => true,
            'subscription' => $subscription->load('plan'),
            'usage' => $usage,
            'status' => $status,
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
        $subscription = $this->subscriptionService->getSubscriptionByProvider($providerId);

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

    public function invoices(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $subscription = $this->subscriptionService->getSubscriptionByProvider($providerId);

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

    public function invoice(string $id): JsonResponse
    {
        $invoice = $this->billingService->getInvoiceById($id);

        if (!$invoice) {
            return response()->json([
                'message' => 'Invoice not found',
            ], 404);
        }

        return response()->json([
            'invoice' => $invoice->load(['subscription.plan', 'payments']),
        ]);
    }

    public function timeline(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $subscription = $this->subscriptionService->getSubscriptionByProvider($providerId);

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
        $request->validate([
            'plan_id' => 'required|uuid|exists:plans,id',
        ]);

        $providerId = $request->attributes->get('provider_id');
        $subscription = $this->subscriptionService->getSubscriptionByProvider($providerId);

        if (!$subscription) {
            return $this->subscriptionRequiredResponse();
        }

        $comparison = $this->planService->comparePlans(
            $subscription->plan_id,
            $request->plan_id
        );

        $subscription = $this->subscriptionService->changePlan(
            $subscription->id,
            $request->plan_id
        );

        return response()->json([
            'subscription' => $subscription->load('plan'),
            'comparison' => $comparison,
        ]);
    }

    public function cancel(Request $request): JsonResponse
    {
        $request->validate([
            'reason' => 'nullable|string',
        ]);

        $providerId = $request->attributes->get('provider_id');
        $subscription = $this->subscriptionService->getSubscriptionByProvider($providerId);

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
        $subscription = $this->subscriptionService->getSubscriptionByProvider($providerId);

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

            // Historical (cancelled/expired) subscription: the trial was used.
            return response()->json([
                'has_subscription' => false,
                'message' => 'This organisation has already used its one-time free trial.',
            ], 409);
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
