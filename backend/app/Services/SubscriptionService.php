<?php

namespace App\Services;

use App\Exceptions\TrialAlreadyConsumedException;
use App\Models\Subscription;
use App\Models\Plan;
use App\Models\BillingEvent;
use App\Models\Organization;
use App\Models\OrganizationTrial;
use App\Models\Provider;
use App\Services\CapabilityResolver;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use InvalidArgumentException;
use RuntimeException;

/**
 * SubscriptionService - Provider-centric subscription management
 * 
 * This service manages subscriptions for all provider types (Provider, Specialist, etc.)
 * Subscriptions are provider-centric, not salon-centric.
 */
class SubscriptionService
{
    /**
     * Approved commercial trial length for a business Organization. Single
     * source of truth so the onboarding path and the membership API cannot
     * drift apart.
     */
    public const TRIAL_DAYS = 30;

    /**
     * How long a `pending_payment` checkout may sit unpaid before the abandon
     * sweep retires it. Generous by design: a genuine gateway payment takes
     * minutes, so a full day cannot race a real purchase, yet an abandoned
     * checkout is cleared promptly so it never lingers as "awaiting payment".
     */
    public const ABANDONED_CHECKOUT_GRACE_HOURS = 24;

    public function __construct(
        private readonly CapabilityResolver $capabilityResolver
    ) {}
    /**
     * The Organization's canonical subscription: the live (trialing/active/
     * past_due) row if one exists, otherwise the most recently created
     * historical row. Historical rows are retained for billing history, but
     * only one live row can exist at a time.
     */
    public function getSubscriptionByOrganization(string $organizationId): ?Subscription
    {
        return Subscription::where('organization_id', $organizationId)
            ->canonical()
            ->first();
    }

    public function getSubscriptionByProvider(string $providerId): ?Subscription
    {
        $provider = Provider::find($providerId);

        if (!$provider || !$provider->organization_id) {
            return null;
        }

        return $this->getSubscriptionByOrganization($provider->organization_id);
    }

    /**
     * The Organization's resumable unpaid checkout, if any.
     *
     * Returns the most recently created `pending_payment` subscription — an
     * unpaid checkout that has NOT yet been retired by the abandoned-checkout
     * sweep. `pending_payment` is deliberately non-live (it grants no access and
     * does not occupy the one-live slot), so this is the backend source of
     * truth for "this Organization has an unfinished payment to continue".
     */
    public function getPendingCheckoutSubscription(string $organizationId): ?Subscription
    {
        return Subscription::where('organization_id', $organizationId)
            ->where('status', Subscription::STATUS_PENDING_PAYMENT)
            ->latest('created_at')
            ->first();
    }

    /**
     * Whether the Organization currently holds a live subscription. Used to
     * refuse a second canonical subscription without being confused by
     * historical (cancelled/expired) rows.
     */
    public function hasLiveSubscription(string $organizationId): bool
    {
        return Subscription::where('organization_id', $organizationId)
            ->live()
            ->exists();
    }

    /**
     * Whether the Organization has ever consumed its one-time free trial.
     *
     * Sourced from the durable `organization_trials` record, never from the
     * Subscription, so deleting or expiring the subscription cannot restore
     * trial eligibility.
     */
    public function hasConsumedTrial(string $organizationId): bool
    {
        return OrganizationTrial::where('organization_id', $organizationId)->exists();
    }


    public function createSubscription(array $data): Subscription
    {
        return DB::transaction(function () use ($data) {
            $subscription = Subscription::create($data);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_created', 'Subscription created', $data);

            return $subscription;
        });
    }

    /**
     * Start a one-time, Organization-owned free trial.
     *
     * The caller may pass either an Organization id or a Provider id; the trial
     * always belongs to the owning Organization and never to a Provider.
     *
     * Eligibility is enforced server-side against the durable
     * `organization_trials` record and the live-subscription constraint, so a
     * second trial is impossible even after the first subscription is deleted
     * or expires.
     *
     * @throws InvalidArgumentException      when no owning Organization exists.
     * @throws TrialAlreadyConsumedException when the Organization already trialed.
     */
    public function startTrial(string $organizationOrProviderId, string $planId, int $trialDays = self::TRIAL_DAYS): Subscription
    {
        $org = Organization::find($organizationOrProviderId)
            ?? Provider::find($organizationOrProviderId)?->organization;

        if (!$org) {
            throw new InvalidArgumentException('A free trial requires an owning Organization.');
        }

        return $this->startTrialForOrganization($org, $planId, $trialDays);
    }

    /**
     * Create the trialing subscription for an Organization and durably record
     * the one-time trial consumption.
     *
     * The OrganizationTrial row is written in the same transaction as the
     * subscription and is never deleted, so deleting or expiring the
     * subscription can never restore trial eligibility. The
     * UNIQUE(organization_id) constraint on organization_trials guarantees the
     * one-trial invariant even under concurrent requests.
     */
    public function startTrialForOrganization(Organization $organization, string $planId, int $trialDays = self::TRIAL_DAYS): Subscription
    {
        try {
            $subscription = DB::transaction(function () use ($organization, $planId, $trialDays) {
                if ($this->hasLiveSubscription($organization->id)) {
                    throw new RuntimeException('An active subscription already exists for this Organization.');
                }

                if ($this->hasConsumedTrial($organization->id)) {
                    throw TrialAlreadyConsumedException::forOrganization($organization->id);
                }

                $plan = Plan::findOrFail($planId);
                $startsAt = Carbon::now();
                $trialEndsAt = Carbon::now()->addDays($trialDays);

                $subscription = Subscription::create([
                    'organization_id' => $organization->id,
                    'plan_id' => $planId,
                    'status' => 'trialing',
                    'billing_cycle' => 'monthly',
                    'trial_ends_at' => $trialEndsAt,
                    'starts_at' => $startsAt,
                    'ends_at' => $trialEndsAt,
                ]);

                // Durable, subscription-independent consumption record. Survives
                // the subscription (subscription_id is nulled on delete).
                OrganizationTrial::create([
                    'organization_id' => $organization->id,
                    'plan_id' => $plan->id,
                    'subscription_id' => $subscription->id,
                    'started_at' => $startsAt,
                    'trial_ends_at' => $trialEndsAt,
                ]);

                $this->recordBillingEvent($subscription->id, 'trial_started', 'Trial started', [
                    'trial_days' => $trialDays,
                    'plan_name' => $plan->name,
                ]);

                return $subscription;
            });
        } catch (QueryException $e) {
            // A concurrent request consumed the trial between our check and the
            // insert; the UNIQUE(organization_id) constraint rejected the second.
            if (str_contains($e->getMessage(), 'organization_trials_organization_id_unique')
                || ($e->errorInfo[0] ?? null) === '23505') {
                throw TrialAlreadyConsumedException::forOrganization($organization->id);
            }

            throw $e;
        }

        // M6: tell the Organization's owner/admin recipients the trial started.
        // This runs only after the trial is durably committed, so an idempotent
        // replay (which never reaches here) can never double-notify, and the
        // per-Organization durable marker makes it safe under retries and
        // concurrent onboarding/API calls. A notification failure must never
        // fail or roll back trial creation, so it is isolated and logged.
        try {
            app(SubscriptionNotificationService::class)->notifyTrialStarted($subscription);
        } catch (\Throwable $e) {
            Log::error('Trial activation notification failed', [
                'subscription_id' => $subscription->id,
                'organization_id' => $subscription->organization_id,
                'error' => $e->getMessage(),
            ]);
        }

        return $subscription;
    }

    public function activateSubscription(string $subscriptionId): Subscription
    {
        return DB::transaction(function () use ($subscriptionId) {
            $subscription = Subscription::findOrFail($subscriptionId);
            $plan = $subscription->plan;

            $subscription->update([
                'status' => 'active',
                'trial_ends_at' => null,
            ]);

            // Set renewal date based on billing cycle
            $renewsAt = $subscription->billing_cycle === 'yearly'
                ? Carbon::now()->addYear()
                : Carbon::now()->addMonth();

            $subscription->update([
                'renews_at' => $renewsAt,
                'ends_at' => $renewsAt,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_updated', 'Subscription activated', [
                'billing_cycle' => $subscription->billing_cycle,
                'renews_at' => $renewsAt->toIso8601String(),
            ]);

            return $subscription->fresh();
        });
    }

    public function changePlan(string $subscriptionId, string $newPlanId): Subscription
    {
        return DB::transaction(function () use ($subscriptionId, $newPlanId) {
            $subscription = Subscription::findOrFail($subscriptionId);
            $oldPlanId = $subscription->plan_id;
            $representativeProviderId = $subscription->representativeProviderId();

            // Check for overage before changing plan
            if ($representativeProviderId) {
                $overageDetected = $this->detectDowngradeOverage($subscription->id, $oldPlanId, $newPlanId, $representativeProviderId);
                
                if ($overageDetected['has_overage']) {
                    // Mark subscription as over limit and grandfathered
                    $subscription->update([
                        'is_over_limit' => true,
                        'is_grandfathered' => true,
                        'grandfathering_metadata' => [
                            'detected_at' => Carbon::now()->toIso8601String(),
                            'old_plan_id' => $oldPlanId,
                            'new_plan_id' => $newPlanId,
                            'overage_resources' => $overageDetected['overage_resources'],
                        ],
                    ]);
                }
            }

            $subscription->update([
                'plan_id' => $newPlanId,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_updated', 'Plan changed', [
                'old_plan_id' => $oldPlanId,
                'new_plan_id' => $newPlanId,
                'overage_detected' => $overageDetected['has_overage'] ?? false,
            ]);

            return $subscription->fresh();
        });
    }

    public function cancelSubscription(string $subscriptionId, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscriptionId, $reason) {
            $subscription = Subscription::findOrFail($subscriptionId);

            $subscription->update([
                'status' => 'cancelled',
                'cancelled_at' => Carbon::now(),
                'cancel_reason' => $reason,
                'renews_at' => null,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_cancelled', 'Subscription cancelled', [
                'reason' => $reason,
            ]);

            return $subscription->fresh();
        });
    }

    public function resumeSubscription(string $subscriptionId): Subscription
    {
        return DB::transaction(function () use ($subscriptionId) {
            $subscription = Subscription::findOrFail($subscriptionId);

            if (!$subscription->cancelled()) {
                throw new \Exception('Subscription is not cancelled');
            }

            $subscription->update([
                'status' => 'active',
                'cancelled_at' => null,
                'cancel_reason' => null,
            ]);

            // Set renewal date
            $renewsAt = $subscription->billing_cycle === 'yearly'
                ? Carbon::now()->addYear()
                : Carbon::now()->addMonth();

            $subscription->update([
                'renews_at' => $renewsAt,
                'ends_at' => $renewsAt,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_updated', 'Subscription resumed', [
                'renews_at' => $renewsAt->toIso8601String(),
            ]);

            return $subscription->fresh();
        });
    }

    public function renewSubscription(string $subscriptionId): Subscription
    {
        return DB::transaction(function () use ($subscriptionId) {
            $subscription = Subscription::findOrFail($subscriptionId);

            if (!$subscription->isActive()) {
                throw new \Exception('Subscription is not active');
            }

            // Calculate new renewal date based on billing cycle
            $renewsAt = $subscription->billing_cycle === 'yearly'
                ? Carbon::now()->addYear()
                : Carbon::now()->addMonth();

            $subscription->update([
                'renews_at' => $renewsAt,
                'ends_at' => $renewsAt,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_renewed', 'Subscription renewed', [
                'billing_cycle' => $subscription->billing_cycle,
                'renews_at' => $renewsAt->toIso8601String(),
            ]);

            return $subscription->fresh();
        });
    }

    public function suspendSubscription(string $subscriptionId, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscriptionId, $reason) {
            $subscription = Subscription::findOrFail($subscriptionId);

            $subscription->update([
                'status' => 'past_due',
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_suspended', 'Subscription suspended', [
                'reason' => $reason,
            ]);

            // Only dispatch the notification if a state transition actually occurred
            if ($subscription->wasChanged('status')) {
                event(new \App\Events\SubscriptionManualPaymentRequired(
                    $subscription->representativeProviderId(),
                    $subscription->id,
                    null
                ));
            }

            return $subscription->fresh();
        });
    }

    /**
     * Transition trialing subscriptions whose trial window has closed to the
     * `expired` state.
     *
     * Idempotent and safe to run repeatedly (or concurrently): the query
     * selects only rows still in the `trialing` state with an elapsed
     * `trial_ends_at`, and each row is re-checked under a row lock before the
     * update so a payment that activated the subscription in the meantime wins.
     *
     * Subscription history and all business data are preserved — no rows are
     * deleted, and the durable `organization_trials` record is left untouched,
     * so an expired trial can never be restarted.
     *
     * @return int number of subscriptions transitioned to `expired`.
     */
    public function expireDueTrials(): int
    {
        // `subscriptions` is FORCE ROW LEVEL SECURITY protected, so the runtime
        // role (tybuel_app, NOBYPASSRLS) cannot see any row without an
        // app.current_organization_id. A scheduled sweep is a cross-tenant,
        // pre-tenant operation: discover the due rows through the sanctioned
        // privileged connection, then perform each transition inside that
        // Organization's RLS context so the write (and its WITH CHECK clause)
        // is scoped to the owning tenant.
        $due = Subscription::on(TenantBootstrap::connectionName())
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', Carbon::now())
            ->get(['id', 'organization_id']);

        $expired = 0;

        foreach ($due as $candidate) {
            $transitioned = RlsContext::run($candidate->organization_id, function () use ($candidate) {
                return DB::transaction(function () use ($candidate) {
                    $subscription = Subscription::whereKey($candidate->id)
                        ->where('status', 'trialing')
                        ->lockForUpdate()
                        ->first();

                    if (!$subscription) {
                        return false;
                    }

                    $subscription->update(['status' => 'expired']);

                    $this->recordBillingEvent($subscription->id, 'trial_ended', 'Trial ended', [
                        'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                    ]);

                    return true;
                });
            });

            if ($transitioned) {
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Retire Organization-owned checkouts that were started but never paid.
     *
     * A `pending_payment` subscription is a self-serve checkout awaiting a
     * gateway payment. If it is left unpaid past the grace window it is
     * transitioned to the terminal `abandoned` status so it no longer lingers
     * as "awaiting payment". Nothing is deleted: the subscription and any
     * invoice/payment history are preserved, and the Organization is untouched.
     *
     * Safety properties:
     *   • Only `pending_payment` rows are considered — paid, trialing and
     *     genuinely overdue (`past_due`) subscriptions are never touched, and
     *     the partial unique index keeps `pending_payment` out of the live slot.
     *   • Idempotent and concurrency-safe: the transition re-checks the status
     *     under a row lock (`FOR UPDATE`), so a second sweep, or a sweep racing
     *     a verified payment, is a no-op — the winner is whichever commits last,
     *     and a payment always activates the row unconditionally
     *     (`activateSubscription`), so a paid checkout can never be left abandoned.
     *   • Cross-tenant safe: `subscriptions` is FORCE ROW LEVEL SECURITY
     *     protected, so stale rows are discovered through the sanctioned
     *     privileged connection and each transition runs inside the owning
     *     Organization's RLS context (mirrors expireDueTrials()).
     *
     * @return int number of checkouts transitioned to `abandoned`.
     */
    public function expireAbandonedCheckouts(int $graceHours = self::ABANDONED_CHECKOUT_GRACE_HOURS): int
    {
        $cutoff = Carbon::now()->subHours($graceHours);

        $stale = Subscription::on(TenantBootstrap::connectionName())
            ->where('status', Subscription::STATUS_PENDING_PAYMENT)
            ->where('created_at', '<=', $cutoff)
            ->get(['id', 'organization_id']);

        $abandoned = 0;

        foreach ($stale as $candidate) {
            $transitioned = RlsContext::run($candidate->organization_id, function () use ($candidate, $graceHours) {
                return DB::transaction(function () use ($candidate, $graceHours) {
                    // Re-check under a row lock: if a verified payment activated
                    // the checkout (or another sweep already retired it) in the
                    // meantime, this finds nothing and changes nothing.
                    $subscription = Subscription::whereKey($candidate->id)
                        ->where('status', Subscription::STATUS_PENDING_PAYMENT)
                        ->lockForUpdate()
                        ->first();

                    if (!$subscription) {
                        return false;
                    }

                    $subscription->update(['status' => Subscription::STATUS_ABANDONED]);

                    $this->recordBillingEvent($subscription->id, 'checkout_abandoned', 'Abandoned checkout expired', [
                        'grace_hours' => $graceHours,
                    ]);

                    return true;
                });
            });

            if ($transitioned) {
                $abandoned++;
            }
        }

        return $abandoned;
    }

    public function checkSubscriptionStatus(string $providerId): array
    {
        $subscription = $this->getSubscriptionByProvider($providerId);

        if (!$subscription) {
            // No subscription yet: report the Organization's trial eligibility so
            // the client can offer the one-time trial instead of a bare "none".
            $organization = Provider::find($providerId)?->organization;
            $trialConsumed = $organization ? $this->hasConsumedTrial($organization->id) : false;

            return [
                'has_subscription' => false,
                'status' => 'none',
                'trial_days' => self::TRIAL_DAYS,
                'trial_consumed' => $trialConsumed,
                'can_start_trial' => $organization !== null && !$trialConsumed,
            ];
        }

        return [
            'has_subscription' => true,
            'status' => $subscription->status,
            'is_active' => $subscription->isActive(),
            'is_trialing' => $subscription->isTrialing(),
            'on_trial' => $subscription->onTrial(),
            'cancelled' => $subscription->cancelled(),
            'on_grace_period' => $subscription->onGracePeriod(),
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'renews_at' => $subscription->renews_at?->toIso8601String(),
            'ends_at' => $subscription->ends_at?->toIso8601String(),
        ];
    }

    private function recordBillingEvent(string $subscriptionId, string $type, string $description, array $payload = []): void
    {
        BillingEvent::create([
            'subscription_id' => $subscriptionId,
            'type' => $type,
            'description' => $description,
            'payload' => $payload,
        ]);
    }

    /**
     * Detect if a plan change would result in overage (downgrade scenario).
     * 
     * @param string $subscriptionId - The subscription ID
     * @param string $oldPlanId - The current plan ID
     * @param string $newPlanId - The new plan ID
     * @param string $providerId - The salon ID
     * @return array - Information about overage detection
     */
    private function detectDowngradeOverage(string $subscriptionId, string $oldPlanId, string $newPlanId, string $providerId): array
    {
        $overageResources = [];
        
        // Get quota resources to check
        $quotaResources = ['STAFF_SEAT', 'BRANCH', 'STORAGE_GB'];
        
        foreach ($quotaResources as $resourceCode) {
            // Get current usage
            $currentUsage = $this->capabilityResolver->usage($providerId, $resourceCode);
            
            // Get new plan limit (without add-ons for downgrade check)
            $newPlanLimit = $this->getPlanLimit($newPlanId, $resourceCode);
            
            // If new plan has lower limit and current usage exceeds it
            if ($newPlanLimit !== -1 && $currentUsage > $newPlanLimit) {
                $overageResources[] = [
                    'resource' => $resourceCode,
                    'current_usage' => $currentUsage,
                    'new_limit' => $newPlanLimit,
                    'overage_amount' => $currentUsage - $newPlanLimit,
                ];
            }
        }
        
        return [
            'has_overage' => count($overageResources) > 0,
            'overage_resources' => $overageResources,
        ];
    }

    /**
     * Get the base limit for a resource from a plan (excluding add-ons).
     * 
     * @param string $planId - The plan ID
     * @param string $resourceCode - The resource code
     * @return int - The limit (-1 for unlimited)
     */
    private function getPlanLimit(string $planId, string $resourceCode): int
    {
        $entitlement = \App\Models\PlanEntitlement::where('plan_id', $planId)
            ->where('resource_code', $resourceCode)
            ->where('is_active', true)
            ->first();

        return $entitlement ? $entitlement->limit : 0;
    }
}
